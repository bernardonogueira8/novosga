# Plano Técnico — Fase 1: Base Modular (Módulos Extras) & Pacientes (CPF + API Lookup)

> **Baseado em**: [`01-modulos-extras-configuracao.md`](01-modulos-extras-configuracao.md) e [`06-pacientes-cadastro-api-cpf.md`](06-pacientes-cadastro-api-cpf.md)
> **Padrões obrigatórios**: [`AGENTS.md`](../AGENTS.md) (PHP >= 8.5, Symfony 7.4, PHPStan L6, PSR-12 + Slevomat, Dual-DB MySQL 8 + PostgreSQL 16, `ClockInterface`, i18n)

---

## 1. Objetivo e Escopo da Fase 1

Entregar toda a **fundação arquitetural** necessária para que o módulo hospitalar de **Agendamento Detalhado (CIMEB)** exista de forma isolada, ativável por unidade, com ocultação automática do agendamento nativo e com a camada de **Pacientes (CPF)** + contrato da **API externa de CPF** prontos e testados.

### Dentro do Escopo (Fase 1)
1. **Administração → Módulos Extras (`/admin/modulos-extras`)**:
   - Tela de configuração para ativar/desativar o módulo `cimeb.scheduling` com escopo **Desativado**, **Todas as Unidades** ou **Unidades específicas**, além de parâmetros iniciais (demanda espontânea como exceção + configuração opcional da API de consulta por CPF).
   - Ocultação **automática** do módulo nativo `novosga.scheduling` no menu principal e nos cards da home sempre que `cimeb.scheduling` estiver ativo para a unidade da sessão.
   - Bloqueio de acesso direto às rotas de `/cimeb.scheduling/*` quando o módulo não estiver habilitado na unidade ativa.
2. **Bundle local isolado `CimebDetailedSchedulingBundle`**:
   - Implementa `Novosga\Module\ModuleInterface` dentro de `src/Module/DetailedScheduling/` (sem tocar em `vendor/novosga/scheduling-bundle`).
   - Integrado automaticamente a `RouterLoader` (`/cimeb.scheduling/*`), `PerfisController` (`ROLE_CIMEB_SCHEDULING`), `ModuleService` e `ModuleAccessVoter`.
   - Layout base (App Shell) fiel ao [`design_system.md`](design_system.md) isolado do Bootstrap 5 global + tela inicial placeholder funcional + navegação preparada para as Fases 2 e 3.
3. **Camada "Pacientes" (sobre `clientes`) + API de Consulta por CPF**:
   - Migration Dual-DB (PostgreSQL + MySQL) ampliando `clientes.nome` de `VARCHAR(60)` para `VARCHAR(150)`.
   - Validação/normalização estrita de **CPF** (11 dígitos + dígitos verificadores) e **Telefone (WhatsApp)** aplicada nos fluxos de Paciente (sem quebrar `ClientesControllerTest`).
   - Busca rápida de pacientes por Nome ou CPF, cadastro rápido com os 4 campos obrigatórios (**CPF, Nome, Data de nascimento, Telefone**), cálculo automático de idade e sugestão de prioridade (`60+` / `80+`).
   - Contrato plugável `PacienteLookupProviderInterface` (`NullPacienteLookupProvider` padrão + `HttpPacienteLookupProvider` configurável).
   - Endpoints JSON internos do módulo para busca, lookup por CPF e cadastro rápido (já reutilizáveis diretamente na Grade do Dia da Fase 3 e na Triagem).

### Fora do Escopo (Fases Seguintes)
- Motor de Turnos/Vagas, divisão automática por hora e tabela `agenda_turnos` (**Fase 2**).
- Fechamento de Agenda e Importação de Feriados (**Fase 2**).
- Calendário de Dias Livres, Grade do Dia completa e Check-in na Triagem (**Fase 3**).
- Integração WhatsApp / OpenWA e régua D-3/D-2/D-1 (**Fase 4**).

---

## 2. Desenho Técnico Detalhado

### 2.1 Bloco A — Motor de Módulos Extras & Visibilidade por Unidade

#### Persistência em `metadata` (`novosga.extra_modules`)
Seguindo exatamente o padrão de [`ApplicationSettingsService`](../src/Service/ApplicationSettingsService.php), salvamos um documento JSON normalizado na tabela `metadata` (namespace `novosga.extra_modules`, name `settings`), evitando criar tabela desnecessária apenas para chave/valor de configuração:

```php
// src/Settings/ExtraModulesSettings.php
final class ExtraModulesSettings
{
    public const SCOPE_DISABLED = 'disabled';
    public const SCOPE_ALL_UNITS = 'all_units';
    public const SCOPE_SPECIFIC_UNITS = 'specific_units';

    public string $detailedSchedulingScope = self::SCOPE_DISABLED;
    /** @var int[] */
    public array $detailedSchedulingUnitIds = [];
    public bool $allowSpontaneousDemand = true;

    // Preparação API externa de CPF (Fase 1 - opcional)
    public bool $cpfLookupEnabled = false;
    public string $cpfLookupUrl = '';           // ex.: https://api.hospital.ba.gov.br/pacientes/{cpf}
    public string $cpfLookupAuthHeader = '';    // ex.: Authorization
    public string $cpfLookupAuthToken = '';     // ex.: Bearer ...
    public int $cpfLookupTimeoutSeconds = 4;
}
```

#### Serviço `App\Service\ExtraModulesSettingsService`
- Dependências: `MetadataRepositoryInterface`, `NormalizerInterface`, `DenormalizerInterface`.
- Métodos principais:
  - `load(): ExtraModulesSettings` (com cache em memória por request, limpo em `save()`).
  - `save(ExtraModulesSettings $settings): void`
  - `isExtraModuleKey(string $moduleKey): bool` → reconhece `'cimeb.scheduling'`.
  - `isEnabledForUnidade(string $moduleKey, ?UnidadeInterface $unidade): bool`:
    - `SCOPE_DISABLED` → `false`
    - `SCOPE_ALL_UNITS` → `true`
    - `SCOPE_SPECIFIC_UNITS` → `$unidade !== null && in_array($unidade->getId(), $settings->detailedSchedulingUnitIds, true)`
  - `isNativeModuleReplacedForUnidade(string $moduleKey, ?UnidadeInterface $unidade): bool`:
    - Se `$moduleKey === 'novosga.scheduling'`, retorna `$this->isEnabledForUnidade('cimeb.scheduling', $unidade)`.
    - Caso contrário, `false`.

#### Integração com `ModuleAccessVoter` e `AccessListener`
1. **[`App\Security\Voter\ModuleAccessVoter`](../src/Security/Voter/ModuleAccessVoter.php)**:
   - Injetar `ExtraModulesSettingsService`.
   - Em `voteOnAttribute()`:
     ```php
     $unidade = $user->getLotacao()?->getUnidade();

     // Módulo extra desativado na unidade -> oculta inclusive para ROLE_ADMIN no menu/home
     if (
         $this->extraModulesSettings->isExtraModuleKey($subject->key)
         && !$this->extraModulesSettings->isEnabledForUnidade($subject->key, $unidade)
     ) {
         return false;
     }

     // Módulo nativo substituído pelo módulo extra ativo na unidade -> oculta automaticamente
     if ($this->extraModulesSettings->isNativeModuleReplacedForUnidade($subject->key, $unidade)) {
         return false;
     }
     ```
   - **Resultado**: tanto `templates/default/index.html.twig` (cards da home) quanto `templates/default/include/menu.html.twig` (dropdown da navbar) usam `is_granted('view', module)` — portanto ambos passam a obedecer automaticamente sem nenhuma gambiarra nos templates!
2. **[`App\EventListener\AccessListener`](../src/EventListener/AccessListener.php)**:
   - Injetar `TokenStorageInterface` e `ExtraModulesSettingsService`.
   - Quando `$isModule !== false`:
     - Se `$this->extraModulesSettings->isExtraModuleKey($isModule)` e **não** estiver ativo na unidade atual do usuário autenticado → redireciona para `/` (ou retorna JSON `403` se `Content-Type: application/json` / AJAX).
3. **Perfis (`/admin/perfis`) e Módulos (`/admin/modulos`)**:
   - Continuam exibindo o bundle instalado para que o administrador possa atribuir `ROLE_CIMEB_SCHEDULING` aos perfis de recepção/coordenação mesmo antes de ligar a chave em produção!

#### Tela Administrativa `/admin/modulos-extras`
- Controller: `App\Controller\Admin\ExtraModulesController` (`#[Route('/admin/modulos-extras', name: 'admin_extra_modules_')]`).
- FormType: `App\Form\Settings\ExtraModulesSettingsFormType`:
  - `ChoiceType` para escopo (`Desativado`, `Todas as unidades`, `Unidades específicas`).
  - `EntityType` (`Unidade::class`, `multiple: true`, `expanded: true` — exibido/habilitado via JS quando escopo = `Unidades específicas`).
  - `CheckboxType` para permitir demanda espontânea como exceção.
  - Seção colapsável **"Integração API de Consulta por CPF (Opcional)"**: ativar/desativar, URL com `{cpf}`, nome do header de autenticação, token/chave e timeout.
- Template: `templates/admin/modulos_extras/index.html.twig` estendendo `admin.html.twig` (tab `'modulos_extras'`).
- Menu lateral em [`templates/admin.html.twig`](../templates/admin.html.twig): adicionar link **"Módulos Extras"** logo abaixo de *"Módulos"* na seção *Sistema*.

---

### 2.2 Bloco B — Bundle Local `CimebDetailedSchedulingBundle`

#### Estrutura de Pastas (`src/Module/DetailedScheduling/`)
```text
src/Module/DetailedScheduling/
├── CimebDetailedSchedulingBundle.php   # implements Novosga\Module\ModuleInterface
├── Controller/
│   ├── DefaultController.php           # GET /cimeb.scheduling/ (App Shell CIMEB)
│   └── PacienteController.php          # JSON: /search, /lookup-cpf/{cpf}, POST /pacientes
├── Dto/
│   ├── CreatePacienteDto.php           # #[MapRequestPayload] com validação estrita de CPF
│   └── PacienteLookupResult.php        # DTO imutável da API de CPF
├── Service/
│   ├── PacienteService.php             # Regras de negócio de Pacientes + sugestão de prioridade
│   ├── PacienteLookupProviderInterface.php
│   ├── NullPacienteLookupProvider.php
│   └── HttpPacienteLookupProvider.php
└── Resources/ (ou templates/cimeb_scheduling/)
```

#### Pontos Críticos de Integração com o NovoSGA
1. **Chave do módulo (`getKeyName()`)**: `'cimeb.scheduling'`
   - Respeita rigorosamente a regex `/\/(\w+\.\w+)\/?(.*)/` de [`AppListener::isModuleRequest()`](../src/EventListener/AppListener.php).
   - Gera role automática `ROLE_CIMEB_SCHEDULING` via `UserProvider::roleName()`.
2. **Descoberta de rotas (`RouterLoader`)**:
   - [`RouterLoader`](../src/Loader/RouterLoader.php) importa `@CimebDetailedSchedulingBundle/Controller/` com prefixo `/cimeb.scheduling`.
   - `CimebDetailedSchedulingBundle::getPath()` deve retornar `__DIR__` (`src/Module/DetailedScheduling`) para que `@CimebDetailedSchedulingBundle/Controller/` resolva exatamente para `src/Module/DetailedScheduling/Controller/`.
   - **Atenção**: como `config/routes.yaml` importa apenas `../src/Controller/`, os controllers em `src/Module/DetailedScheduling/Controller/` **não** serão importados em duplicidade.
   - *(Pré-requisito de execução)*: antes de codificar o bundle, inspecionar `vendor/novosga/core/src/Module/ModuleInterface.php` e `BaseModule.php` dentro do container `app` para confirmar a assinatura exata de todos os métodos!
3. **Registro do Bundle e Services**:
   - `config/bundles.php`: adicionar `App\Module\DetailedScheduling\CimebDetailedSchedulingBundle::class => ['all' => true]`.
   - `config/services.yaml`:
     - Excluir a classe do bundle do auto-registro de serviços (`exclude: '../src/Module/*/Cimeb*Bundle.php'`).
     - Registrar alias `PacienteLookupProviderInterface` apontando para `HttpPacienteLookupProvider` (que delega internamente ou retorna `null` quando `cpfLookupEnabled = false`, mantendo um único ponto de injeção limpo, ou usar factory entre `NullPacienteLookupProvider` e `HttpPacienteLookupProvider`).
4. **Isolamento Visual (Design System CIMEB)**:
   - Criar `templates/cimeb_scheduling/base.html.twig` estendendo `skeleton.html.twig` (que NÃO carrega o Bootstrap navbar do `base.html.twig`), aplicando CSS dedicado `public/css/cimeb-scheduling.css` com as custom properties (tokens de cor, tipografia Red Hat Text / Instrument Sans / Source Code Pro, espaçamentos `4px`/`8px`, raios e transições `120ms`/`200ms`) de [`doc/cimeb/design_system.md`](design_system.md).

---

### 2.3 Bloco C — Pacientes (CPF) & Contrato da API Externa

#### 1. Migration Dual-DB para `clientes.nome`
- Arquivo: `migrations/Version20261211000000.php` (timestamp gerado no momento da criação).
- Objetivo: ampliar `clientes.nome` de `VARCHAR(60)` → `VARCHAR(150)` para nomes completos brasileiros.
- Dual-DB explícito:
  - `MySQLPlatform`: `ALTER TABLE clientes MODIFY nome VARCHAR(150) NOT NULL`
  - `PostgreSQLPlatform`: `ALTER TABLE clientes ALTER COLUMN nome TYPE VARCHAR(150)`
  - `down()` reverte para `VARCHAR(60)` em ambas as plataformas.
- Atualizar `#[ORM\Column(length: 150)]` em [`src/Entity/Cliente.php`](../src/Entity/Cliente.php).
- **Segurança de regressão**: `view_atendimentos` não referencia `clientes.nome`, e todos os testes de [`ClientesControllerTest`](../tests/Controller/Api/ClientesControllerTest.php) continuam passando 100%.

#### 2. Normalizadores e Validador de CPF (`src/Validator/` e `src/Service/`)
- `App\Service\CpfNormalizer`:
  - `digitsOnly(string $cpf): string` (`preg_replace('/\D+/', '', $cpf)`)
  - `format(string $cpf): string` (`000.000.000-00`)
  - `isValid(string $cpf): bool` (11 dígitos, rejeita dígitos repetidos, valida 1º e 2º dígitos verificadores).
- `App\Validator\Cpf` + `App\Validator\CpfValidator` (Constraint Symfony Validator reutilizável em DTOs e Forms).
- `App\Service\PhoneNormalizer`:
  - `digitsOnly(string $phone): string`
  - `normalizeBrazilWhatsApp(string $phone): string` (garante 10–11 dígitos com DDD, ou prefixo `55` quando exportado para WhatsApp).
  - `format(string $phone): string` (`(71) 99999-9999`).

> **Regra de ouro**: a constraint `#[Cpf]` é aplicada em `CreatePacienteDto` (e futuros formulários de Pacientes), **nunca** diretamente na entidade `Cliente`, preservando total compatibilidade com o endpoint legado `/api/clientes` e seus testes.

#### 3. Novos Métodos em `App\Repository\ClienteRepository`
- `findOneByCpf(string $cpfDigits): ?ClienteInterface`:
  - Query DQL usando `REGEX_REPLACE(e.documento, '[^0-9]', '') = :cpf` (100% compatível MySQL 8 + PostgreSQL 16 graças a `App\Doctrine\Functions\RegexReplaceFunction`!).
- `searchPacientes(string $term, int $limit = 10): array`:
  - Se `$term` contém dígitos (`>= 3`), busca por `REGEX_REPLACE(e.documento, '[^0-9]', '') LIKE :digits` **OR** `LOWER(e.nome) LIKE :name`.
  - Ordena por `e.nome ASC`, limitado a `$limit` (padrão `10`, garantindo resposta `< 300ms`).

#### 4. `PacienteService` & Sugestão Inteligente de Prioridade
- `search(string $term, int $limit = 10): array` → retorna lista serializada pronta para a UI (`id`, `nome`, `cpf`, `cpfFormatado`, `dataNascimento`, `idade`, `telefone`, `telefoneFormatado`, `suggestedPriorityId`).
- `lookupByCpf(string $cpf): array`:
  1. Valida CPF via `CpfNormalizer::isValid()`; se inválido, lança erro de validação (422).
  2. Busca na base local (`ClienteRepository::findOneByCpf()`). Se encontrar → retorna `{ source: 'local', found: true, paciente: ... }`.
  3. Se não encontrar localmente → chama `PacienteLookupProviderInterface::findByCpf($cpfDigits)`.
     - Se retornar `PacienteLookupResult` → retorna `{ source: 'external_api', found: true, paciente: ... }` (pré-preenche o modal de cadastro rápido sem persistir antes da conferência do recepcionista!).
     - Se retornar `null` ou erro de rede/timeout → retorna `{ source: 'none', found: false, externalUnavailable: bool }`.
- `create(CreatePacienteDto $dto): ClienteInterface`:
  - Normaliza CPF (11 dígitos) e telefone.
  - Verifica unicidade (`findOneByCpf`); se já existir, retorna `409 Conflict` com os dados do paciente existente para evitar duplicidade.
  - Valida `dataNascimento` (`<= $clock->now()`, idade `<= 130`).
  - Persiste em `clientes` e retorna o paciente criado.
- `suggestPriority(?DateTimeInterface $dataNascimento): ?PrioridadeInterface`:
  - Calcula idade usando `Psr\Clock\ClockInterface` (`$this->clock->now()`).
  - Consulta prioridades ativas (`PrioridadeRepository`): se idade `>= 80`, busca prioridade ativa com maior peso/menção `80` (fallback: maior prioridade ativa `peso > 0`); se idade `>= 60`, busca prioridade ativa de idoso/prioridade (`peso > 0`); caso contrário retorna prioridade normal (`peso = 0`).

#### 5. `HttpPacienteLookupProvider` (Preparado para API Externa)
- Implementa `PacienteLookupProviderInterface`.
- Quando `cpfLookupEnabled === false` ou `cpfLookupUrl === ''`: retorna `null` imediatamente (zero chamadas HTTP).
- Quando habilitado:
  - Substitui `{cpf}` na URL configurada, aplica header de autenticação configurado (ex.: `Authorization: Bearer ...`) e `timeout` (padrão `4s`).
  - Mapeia JSON de resposta (suportando chaves comuns `nome`/`name`, `dataNascimento`/`data_nascimento`/`birth_date`, `telefone`/`phone`/`celular`) para `PacienteLookupResult`.
  - Captura `TransportExceptionInterface` / `HttpExceptionInterface` → loga apenas status/erro (sem PII!) e retorna `null` com flag de indisponibilidade, **nunca travando a recepção**.

---

## 3. Inventário de Arquivos (Criar e Modificar)

### Novos Arquivos
| Arquivo | Responsabilidade |
|---|---|
| `migrations/Version20261211000000.php` | Migration Dual-DB: amplia `clientes.nome` para `VARCHAR(150)` |
| `src/Settings/ExtraModulesSettings.php` | DTO de configurações dos Módulos Extras + API CPF |
| `src/Service/ExtraModulesSettingsService.php` | Leitura/gravação em `metadata` e checagem por Unidade |
| `src/Form/Settings/ExtraModulesSettingsFormType.php` | Formulário admin de Módulos Extras |
| `src/Controller/Admin/ExtraModulesController.php` | Rota `/admin/modulos-extras` (`ROLE_ADMIN`) |
| `templates/admin/modulos_extras/index.html.twig` | Tela administrativa de Módulos Extras |
| `src/Service/CpfNormalizer.php` | Normalização, formatação e validação matemática de CPF |
| `src/Service/PhoneNormalizer.php` | Normalização e formatação de telefone BR (WhatsApp) |
| `src/Validator/Cpf.php` + `src/Validator/CpfValidator.php` | Constraint Symfony Validator de CPF |
| `src/Module/DetailedScheduling/CimebDetailedSchedulingBundle.php` | Bundle local (`ModuleInterface`, chave `cimeb.scheduling`) |
| `src/Module/DetailedScheduling/Controller/DefaultController.php` | Tela inicial do módulo (App Shell CIMEB) |
| `src/Module/DetailedScheduling/Controller/PacienteController.php` | Endpoints internos de busca, lookup CPF e cadastro rápido |
| `src/Module/DetailedScheduling/Dto/CreatePacienteDto.php` | DTO validado (CPF, Nome, Data de nascimento, Telefone) |
| `src/Module/DetailedScheduling/Dto/PacienteLookupResult.php` | DTO de retorno da API externa de CPF |
| `src/Module/DetailedScheduling/Service/PacienteLookupProviderInterface.php` | Contrato plugável para consulta externa por CPF |
| `src/Module/DetailedScheduling/Service/NullPacienteLookupProvider.php` | Implementação no-op padrão |
| `src/Module/DetailedScheduling/Service/HttpPacienteLookupProvider.php` | Cliente HTTP seguro para API externa de CPF |
| `src/Module/DetailedScheduling/Service/PacienteService.php` | Regras de negócio de Pacientes + sugestão de prioridade |
| `templates/cimeb_scheduling/base.html.twig` + `index.html.twig` | App Shell isolado do Design System CIMEB |
| `public/css/cimeb-scheduling.css` | Tokens CSS do Design System CIMEB (`design_system.md`) |
| `translations/CimebDetailedSchedulingBundle.{pt_BR,en,es}.xlf` | Traduções do novo módulo |
| `tests/...` (6–7 arquivos de testes unitários e funcionais) | Cobertura completa de toda a Fase 1 |

### Arquivos Existentes a Modificar (Cirúrgicos)
| Arquivo | Alteração |
|---|---|
| `config/bundles.php` | Registrar `CimebDetailedSchedulingBundle` |
| `config/services.yaml` | Excluir `Cimeb*Bundle.php` do auto-scan e mapear `PacienteLookupProviderInterface` |
| `src/Entity/Cliente.php` | Atualizar `#[ORM\Column(length: 150)]` em `$nome` |
| `src/Repository/ClienteRepository.php` | Adicionar `findOneByCpf()` e `searchPacientes()` (cross-DB com `REGEX_REPLACE`) |
| `src/Security/Voter/ModuleAccessVoter.php` | Regras de visibilidade de módulo extra e ocultação automática de `novosga.scheduling` por unidade |
| `src/EventListener/AccessListener.php` | Bloquear acesso direto por URL quando módulo extra estiver inativo na unidade |
| `templates/admin.html.twig` | Adicionar item de menu *"Módulos Extras"* em *Sistema* |
| `translations/messages.{pt_BR,en,es}.xlf` | Adicionar chaves de tradução de *Módulos Extras* e *Pacientes* |

---

## 4. Ordem de Execução Recomendada

1. **Etapa 1 — Inspeção de contrato no container**: verificar `vendor/novosga/core/src/Module/ModuleInterface.php` (e `BaseModule`) dentro do container `app` para garantir assinatura exata do bundle.
2. **Etapa 2 — Migration & Entidade `Cliente`**: criar migration Dual-DB (`clientes.nome` → `150`), atualizar `Cliente.php` e métodos em `ClienteRepository.php`.
3. **Etapa 3 — Validação & Serviços de Paciente / CPF**: implementar `CpfNormalizer`, `PhoneNormalizer`, `Cpf`/`CpfValidator`, `PacienteLookupProviderInterface`, `NullPacienteLookupProvider`, `HttpPacienteLookupProvider` e `PacienteService`.
4. **Etapa 4 — Motor de Módulos Extras & Segurança**: implementar `ExtraModulesSettings`, `ExtraModulesSettingsService`, atualizar `ModuleAccessVoter` + `AccessListener`, criar `ExtraModulesController` + FormType + template + item no menu `/admin`.
5. **Etapa 5 — Bundle `CimebDetailedSchedulingBundle` & Endpoints de Pacientes**: criar o bundle local, registrar em `config/bundles.php`, criar `DefaultController` (App Shell CIMEB) + `PacienteController` (`/search`, `/lookup-cpf/{cpf}`, `POST /pacientes`) + traduções.
6. **Etapa 6 — Testes & Validação Completa (CI)**: escrever testes unitários e funcionais e rodar dentro do container `app`:
   - `vendor/bin/phpcs`
   - `vendor/bin/phpstan`
   - `php bin/console lint:yaml config` & `php bin/console lint:yaml translations`
   - `php bin/console doctrine:migrations:migrate --no-interaction --env=test`
   - `vendor/bin/phpunit`

---

## 5. Riscos Técnicos e Mitigações

| Risco | Mitigação |
|---|---|
| `ClientesControllerTest` falhar se validação de CPF for colocada na entidade `Cliente` | Aplicar `#[Cpf]` apenas em `CreatePacienteDto` e `PacienteService`, mantendo `Cliente::$documento` compatível com `/api/clientes`. |
| Conflito de rotas entre `config/routes.yaml` e `RouterLoader` | Colocar controllers do módulo em `src/Module/DetailedScheduling/Controller/` (fora de `src/Controller/`), deixando apenas `RouterLoader` importá-los com prefixo `/cimeb.scheduling`. |
| Quebra de regex em `AppListener::isModuleRequest()` | Usar chave exatamente no formato `palavra.palavra` → `cimeb.scheduling`. |
| Incompatibilidade SQL entre PostgreSQL e MySQL na migration ou busca por CPF | Branch explícito `MySQLPlatform` / `PostgreSQLPlatform` na migration e uso de `REGEX_REPLACE(...)` já existente em DQL. |
| Conflito de estilos Bootstrap 5 vs. Design System CIMEB | Layout do módulo estende `skeleton.html.twig` com `cimeb-scheduling.css` dedicado e escopado. |
| Vazamento de credenciais/PII da API de CPF | Chamada HTTP executada exclusivamente no backend (`HttpPacienteLookupProvider`), timeout de 4s e logs sem payload pessoal. |
