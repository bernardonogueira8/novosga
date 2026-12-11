# 01 — Configuração de Módulos Extras e Arquitetura do Novo Módulo de Agendamento

> **Status**: Requisitos refinados e validados

## 1. Visão Geral e Motivação

O NovoSGA já possui o módulo nativo de agendamento (`novosga/scheduling-bundle`), porém ele não atende à complexidade operacional de um ambiente hospitalar onde **quase 100% dos atendimentos são agendados por tipo de serviço**, com controle rigoroso de grade horária, turnos, vagas e bloqueios.

Para evoluir o sistema **sem quebrar compatibilidade** com o núcleo e com o módulo original, adotaremos duas diretrizes estruturais:
1. **Preservar intacto** o módulo `novosga/scheduling-bundle` existente.
2. Criar na área administrativa/configurações uma opção dedicada de **"Módulos Extras"**, onde o novo módulo de **Agendamento Detalhado (CIMEB)** poderá ser habilitado (**por Unidade** ou para **Todas as Unidades**) e parametrizado.

---

## 2. Objetivos de Negócio

- Permitir que a unidade opere no modelo **Agendamento-Primeiro** (atendimento agendado como regra, demanda espontânea apenas como exceção controlada).
- Manter o código customizado isolado e ativável via configuração administrativa (**Módulos Extras**), facilitando futuras atualizações do NovoSGA (`v2.4+`) e a adição de novos módulos institucionais no futuro.
- Integrar o novo módulo ao sistema de permissões (`Perfil` / `Lotacao` / `ROLE_*`) e ao fluxo oficial de senhas (`AtendimentoService::distribuiSenha()`).

---

## 3. Requisitos Funcionais

### RF-01.1 — Seção "Módulos Extras" na Administração
- Em `/admin` (Configurações do sistema), disponibilizar uma aba/seção **"Módulos Extras"** acessível apenas para `ROLE_ADMIN`.
- A tela deve listar os módulos extras registrados (inicialmente: **Agendamento Detalhado**), exibindo:
  - Nome, descrição e versão/status.
  - **Escopo de ativação** *(decisão validada)*:
    - **Desativado**
    - **Ativo para Todas as Unidades**
    - **Ativo por Unidade** (seletor múltiplo das unidades onde o módulo estará habilitado).
  - Botão de **Configurações do Módulo** (parâmetros específicos, como: permitir demanda espontânea como exceção, tolerância de atraso, API de consulta por CPF e integração WhatsApp).

### RF-01.2 — Coexistência e Ocultação Automática do Módulo Padrão *(decisão validada)*
- O módulo padrão (`novosga/scheduling-bundle`) **não deve ter seu código-fonte alterado**.
- **Regra confirmada**: quando o módulo extra **Agendamento Detalhado** estiver ativo para a unidade do usuário logado (seja por ativação global *"Todas as Unidades"* ou específica daquela unidade), o módulo de agendamento nativo (`novosga.scheduling`) **deve ser ocultado automaticamente do menu principal**, evitando confusão operacional na recepção.
- Em unidades onde o Agendamento Detalhado **não** estiver ativado, o NovoSGA continua exibindo o módulo de agendamento padrão normalmente.

### RF-01.3 — Modo Operacional: Agendado com Exceção de Demanda Espontânea
- Permitir configurar o comportamento padrão da unidade/serviço para priorizar atendimentos oriundos de agendamento.
- Demanda espontânea (paciente sem agendamento prévio) é tratada como **exceção controlada** (via fluxo de **Encaixe / Demanda Espontânea** com registro explícito para rastreabilidade em relatórios).

### RF-01.4 — Controle de Acesso (RBAC)
- O novo módulo integra-se ao mecanismo nativo do NovoSGA (`ModuleInterface`, `RouterLoader`, `UserProvider::roleName()`, `AccessListener`, `ModuleAccessVoter`):
  - Chave do módulo: `cimeb.scheduling` (gerando role `ROLE_CIMEB_SCHEDULING`).
  - Permissões granulares internas recomendadas:
    - **Recepção / Agendamento**: consultar calendário, agendar paciente, buscar/cadastrar paciente, liberar vaga, registrar encaixe.
    - **Coordenação / Gestão**: configurar turnos/vagas, ajustar vagas do dia, registrar/reabrir fechamentos de agenda e importar feriados.
    - **Administração**: habilitar/desabilitar Módulos Extras, escopo por unidade e integrações (API CPF / WhatsApp).

---

## 4. Decisão Arquitetural de Empacotamento *(definida)*

### Escolha: **Bundle local isolado dentro do repositório `novosga`**
- Estrutura recomendada: pasta dedicada `src/Module/DetailedScheduling/` (ou `packages/cimeb-scheduling-bundle/` via Composer `path` repository) contendo um Symfony Bundle próprio que implementa `Novosga\Module\ModuleInterface`, registrado em `config/bundles.php`.
- **Justificativa técnica**:
  1. **Agilidade no desenvolvimento**: evita gerenciar múltiplos repositórios Git/Composer/CI durante a construção e refinamento das 4 fases; funciona imediatamente com o hot-reload do `compose.dev.yaml`, `phpcs`, `phpstan` e `phpunit`.
  2. **Integração nativa**: por implementar `ModuleInterface`, o `ModuleService` e o `RouterLoader` do NovoSGA já reconhecem automaticamente rotas, permissões de `Perfil` e menu — bastando filtrar a visibilidade no `ModuleService` conforme o escopo ativo por Unidade.
  3. **Portabilidade futura**: mantendo entidades, serviços, templates e rotas encapsulados no próprio namespace, extrair para um pacote Composer independente no futuro (caso outros hospitais queiram instalar) exige esforço mínimo.

### Persistência de Configurações & Dual-DB
- Ativação global (`all_units: bool`) armazenada em `metadata` (`novosga.extra_modules`); ativação por unidade armazenada em `unidades_metadata` (ou lista `enabled_unit_ids` em `metadata`), consultável via serviço dedicado `ExtraModulesSettingsService`.
- Todas as novas tabelas terão migrations Doctrine compatíveis com **PostgreSQL 16** e **MySQL 8**.
- Reaproveitamento integral das entidades core (`Unidade`, `Servico`, `Prioridade`, `Cliente` → Pacientes, `Agendamento`, `AtendimentoService`).

---

## 5. Critérios de Aceite

- [ ] Existe seção **"Módulos Extras"** na área administrativa (`/admin`), protegida por `ROLE_ADMIN`.
- [ ] É possível ativar o módulo **Agendamento Detalhado** para **Todas as Unidades** ou selecionar **Unidades específicas**, sem alterar arquivos em `vendor/novosga/scheduling-bundle`.
- [ ] Quando ativo para a unidade em sessão, o módulo nativo `novosga.scheduling` é **ocultado automaticamente** do menu principal, exibindo apenas o Agendamento Detalhado.
- [ ] Quando desativado para a unidade, o módulo extra fica oculto/inacessível e o módulo nativo volta a ser exibido normalmente.
- [ ] O módulo respeita permissões de `Perfil` (`ROLE_CIMEB_SCHEDULING`) e `ROLE_ADMIN`.
