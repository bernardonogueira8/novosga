# Memória Técnica do Projeto — NovoSGA (`v2.4`)

> Documento de referência rápida para resgate de memória arquitetural, domínio, rotas, banco de dados, eventos, testes e armadilhas conhecidas do **NovoSGA** (`novosga/novosga`).
> Para regras operacionais diretas para agentes de código, veja [`AGENTS.md`](../AGENTS.md).

---

## 1. Visão Geral e Stack Tecnológica

O **NovoSGA** é um sistema open-source de gerenciamento de filas e senhas de atendimento (mantido pela comunidade NovoSGA e pela Mangati). Este repositório é a **aplicação host Symfony** que implementa os contratos do `novosga/core` e agrega os bundles oficiais de funcionalidades.

| Camada | Tecnologia / Versão (branch `v2.4`) | Observações |
|---|---|---|
| Linguagem | **PHP `>= 8.5`** | Platform travada em `8.5.0` no `composer.json`; atualizado para PHP 8.5 no runtime |
| Framework | **Symfony `7.4.*`** | Flex, Security, Form, Validator, Serializer, Translation, Messenger, Clock |
| ORM / Migrations | **Doctrine ORM `^3.7`**, Bundle `^3.3`, Migrations `^4.0` | Suporte dual obrigatório: **MySQL 8** e **PostgreSQL 15/16** |
| Runtime HTTP | **FrankenPHP `1.13-php8.5-alpine`** | Caddy + Mercure embutido (`etc/Caddyfile`, `protocol_version_compatibility 8`) |
| Tempo Real | **Mercure** (`symfony/mercure-bundle ^0.3.9`) | Publicação via `App\Service\MercureService` |
| Filas Assíncronas | **Symfony Messenger** (`doctrine://default?auto_setup=0`) | Transporte `async` no banco (prod) e `in-memory://` em `test`; retry 3x com backoff 2x |
| Autenticação API | **OAuth2** (`league/oauth2-server-bundle ^2.0`) | Chaves RSA em `config/jwt/{private,public}.pem` |
| Frontend | **Twig + Bootstrap 5 + Vue.js + Moment.js + Symfony UX** | **Sem Node/npm/Webpack/Vite**; assets estáticos em `public/` e controllers Stimulus em `assets/` |
| Qualidade | **PHPCS `^4.0`** (PSR-12 + Slevomat `UnusedUses`), **PHPStan `^2.1`** (Nível 6 + Doctrine), **PHPUnit `^13.4`** | Warnings, notices e deprecations falham o PHPUnit |

### Bundles Oficiais Montados (`config/bundles.php`)

1. `novosga/core` — Contratos (interfaces de entidades, repositórios, serviços, eventos, settings, `ModuleInterface`)
2. `novosga/attendance-bundle` — Módulo de Atendimento (guichê/atendente)
3. `novosga/customers-bundle` — Cadastro e consulta de Clientes
4. `novosga/monitor-bundle` — Monitor de filas em tempo real
5. `novosga/panel-bundle` — Gestão de Painéis de chamada (novo na linha `v2.4`, complementado pelo painel embutido no host)
6. `novosga/reports-bundle` — Relatórios e estatísticas
7. `novosga/scheduling-bundle` — Agendamentos
8. `novosga/settings-bundle` — Configurações da unidade
9. `novosga/triage-bundle` — Triagem / emissão de senhas
10. `novosga/users-bundle` — Gestão de usuários e lotações

---

## 2. Arquitetura Modular e Roteamento

### Inversão de Dependência (`config/services.yaml`)
Todos os bundles consomem interfaces de `Novosga\Repository\*Interface`, `Novosga\Service\*Interface` e `Novosga\Infrastructure\StorageInterface`. A aplicação host fornece as implementações em `App\Repository\*`, `App\Service\*` e `App\Infrastructure\*` e registra os aliases explicitamente em `config/services.yaml`.

### Descoberta Automática de Módulos
- **`App\Service\ModuleService`** percorre `$kernel->getBundles()`, filtra instâncias de `Novosga\Module\ModuleInterface`, traduz nome/descrição usando o domínio do próprio bundle e retorna lista ordenada de `InstalledModule`.
- **`App\Loader\RouterLoader`** (tag `routing.loader`, carregado em `config/routes/novosga_modules.yaml` com `type: novosga.modules`) importa as rotas por atributo de `@<BundleName>/Controller/` e adiciona o prefixo `/<keyName>` (ex.: `/novosga.attendance/...`).
- **Atenção**: `config/routes.yaml` usa explicitamente `path: ../src/Controller/` + `namespace: App\Controller` com `type: attribute` — **não migrar** para `resource: routing.controllers` para não quebrar o prefixo do `RouterLoader`.

---

## 3. Modelo de Dados e Persistência

### 3.1 Mapa de Entidades e Tabelas (`src/Entity/`)

| Entidade | Tabela | Tipo / Herança | Comportamentos Especiais |
|---|---|---|---|
| `Atendimento` | `atendimentos` | Extends `AbstractAtendimento` | Fila/atendimentos ativos do dia/ciclo atual; auto-relacionamento `pai` (`atendimento_id`) em redirecionamentos |
| `AtendimentoCodificado` | `atendimentos_codificados` | Extends `AbstractAtendimentoCodificado` | Serviços efetivamente realizados no encerramento |
| `AtendimentoMeta` | `atendimentos_metadata` | Extends `AbstractMetadata` | Metadados JSON por atendimento ativo |
| `AtendimentoHistorico` | `historico_atendimentos` | Extends `AbstractAtendimento` | Atendimentos arquivados após `acumularAtendimentos` / `novosga:reset` |
| `AtendimentoCodificadoHistorico` | `historico_atendimentos_codificados` | Extends `AbstractAtendimentoCodificado` | Serviços codificados arquivados |
| `AtendimentoHistoricoMeta` | `historico_atendimentos_metadata` | Extends `AbstractMetadata` | Metadados arquivados |
| `ViewAtendimento` | `view_atendimentos` | `readOnly: true`, extends `AbstractAtendimento` | **SQL VIEW** unindo `atendimentos` + `historico_atendimentos` |
| `ViewAtendimentoCodificado` | `view_atendimentos_codificados` | `readOnly: true`, extends `AbstractAtendimentoCodificado` | **SQL VIEW** unindo `atendimentos_codificados` + `historico_atendimentos_codificados` |
| `Unidade` | `unidades` | `SoftDeletable`, `Timestampable` | Possui `timezone` IANA própria; embedded `ConfiguracaoImpressao` |
| `UnidadeMeta` | `unidades_metadata` | Extends `AbstractMetadata` | Ex.: contador de alternância de prioridade (`novosga.swap`) |
| `Departamento` | `departamentos` | `Timestampable` | Agrupamento organizacional |
| `Servico` | `servicos` | `SoftDeletable`, `Timestampable` | Serviços e subserviços (`mestre`), `peso` |
| `ServicoMeta` | `servicos_metadata` | Extends `AbstractMetadata` | Metadados por serviço |
| `ServicoUnidade` | `servicos_unidades` | Associação | Habilita serviço na unidade com `sigla`, `peso`, `tipo` (1=todos, 2=normal, 3=prioridade), `maximo`, `numeroInicial`, `numeroFinal`, `incremento`, `mensagem` |
| `ServicoUsuario` | `servicos_usuarios` | Associação | Define quais serviços um atendente atende em uma unidade + `peso` |
| `Contador` | `contador` | Controle numérico | Contador atual de senha por `(unidade_id, servico_id)`; bloqueado com `SELECT ... FOR UPDATE` |
| `Prioridade` | `prioridades` | `SoftDeletable`, `Timestampable` | `peso = 0` (normal), `peso > 0` (prioritário), `cor` hex |
| `Local` | `locais` | `Timestampable` | Tipo de local físico (Guichê, Sala, etc.) |
| `Usuario` | `usuarios` | `SoftDeletable`, `Timestampable` | `login`, `senha`, `algorithm`, `admin`, `ativo`, `sessionId`, `ultimoAcesso`, `ip` |
| `UsuarioMeta` | `usuarios_metadata` | Extends `AbstractMetadata` | Unidade selecionada (`ATTR_SESSION_UNIDADE`), `UserBehaviorSettings`, contador priority swap |
| `Perfil` | `perfis` | `Timestampable` | Lista de chaves de módulos permitidos (`modulos`) |
| `Lotacao` | `lotacoes` | Associação | Vincula `Usuario` + `Unidade` + `Perfil` |
| `Cliente` | `clientes` | Entidade | `nome`, `documento`, `email`, `telefone`, `dataNascimento`, embedded `Endereco` |
| `ClienteMeta` | `clientes_metadata` | Extends `AbstractMetadata` | Metadados do cliente |
| `Agendamento` | `agendamentos` | Entidade | `cliente`, `unidade`, `servico`, `data`, `hora`, `situacao`, `dataConfirmacao`, `oid` |
| `Painel` | `paineis` | Entidade | Painel web embutido com `publicId` (UUIDv7 gerado em `PainelService::save()`) |
| `PainelServico` | `painel_servicos` | Associação | Serviços exibidos em um `Painel` |
| `PainelMeta` | `paineis_metadata` | Extends `AbstractMetadata` | `PainelSettings` (cores, logo, etc.) sob namespace `novosga.panel` |
| `PainelSenha` | `painel_senha` | Feed de chamadas | Senhas chamadas para exibição no painel (inclui `cor_prioridade`); limpa na acumulação |
| `Webhook` | `webhooks` | `Timestampable` | `name`, `url`, `events`, `headers`, `enabled` |
| `Metadata` | `metadata` | Global KV | Configurações globais sob `novosga.settings` (`appearance`, `behavior`, `queue`) |

**Embeddables**: `Senha` (`senha_sigla`, `senha_numero`), `Endereco`, `ConfiguracaoImpressao`.

### 3.2 Convenções Críticas de Persistência
- **UTC obrigatório no banco**: `App\Doctrine\Types\UTCDateTimeType` e `UTCDateTimeImmutableType` sobrescrevem `datetime` e `datetime_immutable` em `config/packages/doctrine.yaml`. Sempre usar `Psr\Clock\ClockInterface` nos serviços e converter para `$unidade->getDateTimeZone()` na serialização/exibição.
- **Soft Delete automático**: `App\EventListener\DoctrineListener` (escutando `Doctrine\ORM\Events::onFlush`) intercepta deleções de entidades que implementam `SoftDeletableEntityInterface`, re-persiste a entidade e define `deletedAt`. Repositórios usam `App\Repository\SoftDeleteTrait` (`findBy` filtra `deletedAt IS NULL`). Em queries DQL customizadas, filtrar `e.deletedAt IS NULL` explicitamente.
- **Timestamps automáticos**: `App\EventListener\TimestampableEntityListener` preenche `createdAt` (`prePersist`) e `updatedAt` (`preUpdate`) em entidades com `#[ORM\EntityListeners([TimestampableEntityListener::class])]`.
- **Funções DQL cross-DB**:
  - `UNIX_TIMESTAMP(...)` → `App\Doctrine\Functions\UnixTimestampFunction` (`UNIX_TIMESTAMP()` no MySQL; `EXTRACT(EPOCH FROM ...::timestamp)` no PostgreSQL)
  - `REGEX_REPLACE(...)` → `App\Doctrine\Functions\RegexReplaceFunction`
- **Camada de Storage Dual-DB (`src/Infrastructure/`)**:
  - `StorageFactory::createStorage()` escolhe `MySQLStorage` ou `PostgreSQLStorage` conforme `$conn->getDatabasePlatform()`.
  - `RelationalStorage` concentra operações críticas transacionais:
    - `distribui()`: bloqueia linha em `contador` com `SELECT ... FOR UPDATE`, incrementa com wrap-around (`numeroFinal` -> `numeroInicial`), persiste `Atendimento` e confirma `Agendamento` (se houver).
    - `chamar()`: aplica `LockMode::PESSIMISTIC_WRITE` para evitar que dois atendentes chamem a mesma senha simultaneamente.
    - `encerrar()`: persiste `AtendimentoCodificado[]`, eventual redirecionamento (`novoAtendimento`) e o atendimento encerrado na mesma transação.
    - `acumularAtendimentos()`: copia atendimentos (pais primeiro, filhos depois), metadados e codificados para tabelas `historico_*`, limpa tabelas ativas e `painel_senha`, e reinicia `contador` se `atendimentos` ficar vazia. No MySQL, `MySQLStorage` executa `SET foreign_key_checks = 0` antes de acumular/apagar.
    - `apagarDadosAtendimento()`: apaga dados ativos e históricos (da unidade ou de todas) e reinicia contadores.
- **Migrations Dual-DB**: Migrations com DDL complexo carregam arquivos `migrations/sql/<versao>.{mysql,postgres}.sql` selecionando pela plataforma (`MySQLPlatform` / `PostgreSQLPlatform`). No `InstallCommand::runMigrations()`, a conexão DBAL é fechada após migrar para evitar dessincronização de `SAVEPOINT` no MySQL após DDL implícito.

---

## 4. Ciclo de Vida do Atendimento e Ordenação de Fila

### 4.1 Estados e Transições (`App\Service\AtendimentoService`)

```mermaid
stateDiagram-v2
    [*] --> emitida: distribuiSenha()
    emitida --> chamado: chamarAtendimento() / chamarProximo()
    emitida --> cancelada: cancelar()
    chamado --> chamado: chamarSenha() (rechamada no painel)
    chamado --> iniciado: iniciarAtendimento()
    chamado --> nao_compareceu: naoCompareceu()
    chamado --> cancelada: cancelar()
    iniciado --> encerrado: encerrar()
    iniciado --> erro_triagem: redirecionar() (cria novo atendimento filho)
    iniciado --> cancelada: cancelar()
    encerrado --> erro_triagem: redirecionar()
    nao_compareceu --> emitida: reativar()
    cancelada --> emitida: reativar()
```

- **Regras em `distribuiSenha()`**:
  - Usuário não-admin precisa ter `Lotacao` na `Unidade`.
  - Valida compatibilidade entre `ServicoUnidade::tipo` (2 = somente normal, 3 = somente prioridade) e `Prioridade::peso`.
  - Valida limite máximo diário (`ServicoUnidade::maximo`).
  - Se houver `Agendamento`, valida `SITUACAO_AGENDADO`, unidade/serviço e atraso máximo (`BehaviorSettings::appointmentConfirmationDelay`, padrão 60 min) no timezone da `Unidade`.
- **Regras em `getAtendimentoAndamento()`**: se um usuário ficar preso a múltiplos atendimentos ativos (BUG #213), libera todos de volta para a fila e retorna `null`.
- **Cálculo de Tempos** (salvos em segundos como `int`, expostos como `DateInterval`):
  - `tempoEspera`: `dataChamada - dataChegada`
  - `tempoDeslocamento`: `dataInicio - dataChamada`
  - `tempoAtendimento`: `dataFim - dataInicio`
  - `tempoPermanencia`: `dataFim - dataChegada`

### 4.2 Ordenação de Fila (`FilaService` + `DefaultQueueOrderingService`)
1. `FilaService` monta a `QueryBuilder` (filtrando `status = SENHA_EMITIDA`, `unidade`, serviços do usuário e `tipoFila`: `todos`, `normal`, `prioridade`, `agendamento`).
2. Dispara `Novosga\Event\QueueOrderingEvent($unidade, $usuario, $builder)`.
3. `QueueOrderingSubscriber` delega para `QueueOrderingServiceInterface` (`App\Service\DefaultQueueOrderingService`).
4. `DefaultQueueOrderingService` lê `QueueSettings::$ordering` e aplica ordenação combinável por: `dataAgendamento`, `dataChegada`, `prioridade`, `servico`, `servicoUsuario`, `servicoUnidade` e `balanceamento` (`(UNIX_TIMESTAMP(:now) - UNIX_TIMESTAMP(atendimento.dataChegada)) * (prioridade.peso + 1)`).
5. **Alternância de Prioridade (Priority Swap)**: `TicketSubscriber` escuta `TicketFirstReplyEvent` e atualiza o contador de atendimentos prioritários consecutivos em `TicketPrioritySwapService` (por `unity` ou `user`, via metadata `novosga.swap / priority_count`). Quando atinge `prioritySwapCount`, `shouldIgnorePriority()` ignora ordenação por prioridade/balanceamento para chamar uma senha normal.

---

## 5. Tempo Real (Mercure) e Webhooks Assíncronos

### 5.1 Tópicos Mercure (`App\Service\MercureService`)

| Método | Tópicos publicados | `type` no `MercureEvent` | Payload |
|---|---|---|---|
| `notificaFilaUnidade(?Unidade)` | `/unidades/{id}/fila`, `/fila` | `queue.unity`, `queue.global` | `['id' => ...]` / `[]` |
| `notificaFilaUsuario(Usuario)` | `/usuarios/{id}/fila` | `queue.user` | `['id' => ...]` |
| `notificaPainel(Atendimento)` | `/paineis`, `/unidades/{unidadeId}/painel` | `panel.ticket` | `['id' => $atendimentoId]` |
| `notificaAtendimento(Atendimento, ?Usuario)` | `/atendimentos/{id}`, `/unidades/{unidadeId}/fila`, opcional `/usuarios/{userId}/fila` | `ticket` | `['id' => $atendimentoId]` |

> Falhas de publicação (`Symfony\Component\Mercure\Exception\RuntimeException`) são logadas sem interromper o fluxo principal do atendimento.

### 5.2 Eventos de Ticket e Webhooks (`src/Types/WebhookEvent.php`)

Fluxo: `AtendimentoService` dispara `Ticket*Event` → `WebhookSubscriber` converte em `SendWebhookMessage` → Symfony Messenger (`async`) → `SendWebhookMessageHandler` → `WebhookService::sendWebhook()` → `WebhookDispatcher::dispatch()` (POST JSON com header `x-webhook-event`).

| Evento Symfony (`Novosga\Event\*`) | `WebhookEvent` (`x-webhook-event`) | Payload |
|---|---|---|
| `TicketCreatedEvent` | `ticket.created` | `$atendimento->jsonSerialize()` |
| `TicketFirstReplyEvent` | `ticket.first_reply` | `$atendimento->jsonSerialize()` |
| `TicketCalledEvent` | `ticket.called` | `$atendimento->jsonSerialize()` |
| `TicketStartEvent` | `ticket.start` | `$atendimento->jsonSerialize()` |
| `TicketFinishedEvent` | `ticket.finished` | `$atendimento->jsonSerialize()` |
| `TicketNoShowEvent` | `ticket.no_show` | `$atendimento->jsonSerialize()` |
| `TicketCanceledEvent` | `ticket.canceled` | `$atendimento->jsonSerialize()` |
| `TicketReactivedEvent` | `ticket.reactive` | `$atendimento->jsonSerialize()` |
| `TicketTransferedEvent` | `ticket.transferred` | `$atendimento->jsonSerialize()` |
| `TicketRedirectedEvent` | `ticket.redirected` | `[$anterior->jsonSerialize(), $novo->jsonSerialize()]` |

*(Além destes, `AtendimentoService` também dispara `Pre*Event` antes de cada ação e `PreTicketsResetEvent` / `TicketsResetEvent` em `acumularAtendimentos()`.)*

**Webhooks Pré-definidos (`App\Webhook\PredefinedWebhookDefinition`)**:
- `mangati-monitor` (todos os 10 eventos)
- `mangati-avaliacao` (`ticket.finished`)
- `mangati-notificacao` (`ticket.created`, `ticket.first_reply`)

---

## 6. Segurança, Autenticação e Controle de Acesso

### Firewalls (`config/packages/security.yaml`)
1. `dev`: `^/(_profiler|_wdt|assets|build)/` — sem segurança.
2. `oauth_token`: `^/api/token$` — público (emissão de token OAuth2).
3. `api`: `^/(api|\w+\.\w+/api)` — `stateless: true`, `oauth2: true` (protege tanto `/api/*` quanto APIs internas de módulos como `/novosga.attendance/api/*`).
4. `main`: sessão web stateful (`UserProvider`, `UserChecker`, `LoginFormAuthenticator`, logout em `/logout`).

### Access Control
- `^/api/token$` → `PUBLIC_ACCESS`
- `^/(api|\w+\.\w+/api)` → `IS_AUTHENTICATED_FULLY`
- `^/login` → `PUBLIC_ACCESS`
- `^/painel` → `PUBLIC_ACCESS`
- `^/admin` → `ROLE_ADMIN`
- `^/` → `IS_AUTHENTICATED_REMEMBERED`

### Detalhes Importantes de Segurança
- **Resolução de Unidade e Roles (`App\Security\UserProvider`)**:
  - Carrega a unidade ativa do usuário a partir do metadado `UsuarioService::ATTR_SESSION_UNIDADE` (fallback: primeira unidade disponível).
  - Para não-admins, busca `Lotacao` nessa unidade e transforma cada chave de módulo do `Perfil` em `ROLE_` + `strtoupper(str_replace('.', '_', $module))` (ex.: `novosga.attendance` → `ROLE_NOVOSGA_ATTENDANCE`).
  - `AccessListener` (priority 7) e `ModuleAccessVoter` (`view` sobre `InstalledModule`) validam acesso.
- **Sessão Única na Web**:
  - `UserSessionIdSubscriber` grava `sessionId`, `ultimoAcesso` e `ip` em `LoginSuccessEvent` (ignora `OAuth2Token`).
  - `SessionListener` (priority 6) compara `$user->getSessionId()` com o ID da sessão atual em requisições web; se divergir, retorna `Envelope` com `sessionStatus: 'inactive'` em AJAX ou redireciona para `/logout`.
- **OAuth2 (`config/packages/league_oauth2_server.yaml`)**:
  - `enable_password_grant: false` em dev/prod; `true` apenas em `when@test`.
  - `allow_plaintext_secrets: false` (secrets sempre com hash).
  - `UserResolveSubscriber` resolve usuário/senha para grant `password`.
  - Obs.: `config/packages/fos_oauth_server.yaml` é arquivo legado comentado (mantido apenas como referência histórica).
- **Hashers de Senha**: `auto`, `bcrypt` (cost 12; cost 4 em `test`) e `md5` legado para migração/compatibilidade.

---

## 7. Catálogo de Rotas Principais

### 7.1 Web Core & Painel Público
- `GET /` (`home`), `GET /ping`, `GET /about`, `GET /menu`, `GET /unidades`, `POST /set_unidade/{id}` — `DefaultController`
- `GET /login`, `/logout` — `SecurityController`
- `GET|POST /profile/`, `POST /profile/password` — `ProfileController`
- `GET /painel/{publicId}` (`painel_show`), `GET /painel/{publicId}/data` (`painel_data`) — `PainelController` (público, Vue.js + Mercure + consulta `PainelSenha` max 10)

### 7.2 Administração (`/admin`, exige `ROLE_ADMIN`)
- `/admin/` (configurações gerais: aparência, comportamento, fila), `/admin/dados`, `DELETE /admin/remove-settings-file`, `POST /admin/acumular_atendimentos`, `POST /admin/limpar_atendimentos` — `AdminController`
- `/admin/api/` + `GET|POST /admin/api/oauth-clients`, `DELETE /admin/api/oauth-clients/{identifier}` — `Admin\ApiController`
- CRUDs em `/admin/{departamentos,locais,perfis,prioridades,servicos,unidades}` (`index`, `new`, `{id}/edit`, `{id}/delete`)
- `/admin/modulos/` — `Admin\ModulosController`
- `/admin/webhooks/` (`index`, `new`, `new/manual`, `new/predefined/{key}`, `{id}/edit`, `{id}/delete`) — `Admin\WebhooksController`

### 7.3 API REST (`/api`, OAuth2 Bearer JWT)
- Base CRUD: `ApiCrudController` + traits `Actions\{Get,Find,Post,Put,Delete}Trait` (suporta `?q=campo:valor`, `sort`, `order`, `limit`, `offset` sobre `getSearchableFields()`).
- **Triagem (`TriagemController`)**:
  - `POST /api/distribui` — Emite nova senha (`#[MapRequestPayload] NovaSenha`, retorna `201`)
  - `GET /api/print/{id}` — HTML de impressão da senha (valida header `X-HASH` ou query `hash` com `$atendimento->hash()`)
- **Atendimentos (`AtendimentosController` + `AtendimentosHistoricoController`)**:
  - `GET /api/atendimentos`, `GET /api/atendimentos/{id}`
  - `POST /api/atendimentos/{id}/chamar` (`ChamarAtendimento` DTO)
  - `POST /api/atendimentos/{id}/iniciar`
  - `POST /api/atendimentos/{id}/encerrar` (`EncerrarAtendimento` DTO)
  - `GET /api/atendimentoshistorico`, `GET /api/atendimentoshistorico/{id}`
- **Filas (`FilasController`)**:
  - `GET /api/filas/{unidadeId}`
  - `PUT /api/filas`
- **Painel (`Api\PainelController`)**:
  - `GET /api/unidades/{id}/painel?servicos=1,2` (últimas 10 `PainelSenha`)
- **Unidades (`UnidadesController`)**:
  - CRUD + `GET /api/unidades/{id}/servicos`, `GET /api/unidades/{id}/atendimentos`
- **Outros recursos CRUD**: `/api/agendamentos`, `/api/clientes`, `/api/departamentos`, `/api/locais`, `/api/prioridades`, `/api/servicos`, `/api/usuarios`, `/api` (`Api\DefaultController`).

### Formato de Erro & CORS
- **`JsonExceptionListener`** (priority 1000):
  - Rotas API (`^/(api|\w+\.\w+/api)`): `{ "code": int, "error": string|array, "detail": ?string }` (validações de `MapRequestPayload` viram mapa `campo => mensagem`).
  - Rotas Web com `Content-Type: application/json`: `Novosga\Http\Envelope`.
- **`CorsListener`** (priority 700): responde `OPTIONS` e adiciona `Access-Control-Allow-Origin`, `Access-Control-Allow-Credentials: true`, `Access-Control-Allow-Headers: Authorization, Content-type, X-Hash` para requisições API.

---

## 8. Frontend, i18n e Operação (Docker / CLI)

- **Frontend**: `templates/skeleton.html.twig` → `templates/base.html.twig` / `templates/admin.html.twig` / `templates/painel/show.html.twig`. Assets servidos diretamente de `public/` (`bootstrap.bundle.min.js`, `vue.min.js`, `moment-with-locales.min.js`, `script.js`, `admin.js`, `painel.js`, temas Bootswatch em `public/css/themes/`).
- **Traduções**: `translations/messages.{en,en_US,es,es_AR,pt_BR,pt_PT}.xlf` (padrão `APP_LANGUAGE=pt_BR`).
- **Validações**: `config/validation/{Local,Lotacao,Perfil,Servico,Unidade,Usuario}.yml` + atributos PHP em DTOs (`src/Dto/`).
- **Docker / Produção**:
  - `Dockerfile`: stage `cert` gera chaves RSA em `/app/config/jwt`; stage `runtime` usa `mangati/frankenphp:1.13-php8.5-alpine`, roda como `USER 65534`, expõe porta `8080`, compila `.env.local.php` (`composer dump-env prod`).
  - `etc/Caddyfile`: serve `public/` na porta `8080` com Mercure embutido (`protocol_version_compatibility 8`, `anonymous`, `cors_origins *`) e redação de `authorization` nos logs.
  - `etc/setup.sh`: roda `php bin/console novosga:install`.
  - `etc/consumer.sh`: faz `messenger:setup-transports` e loop de `messenger:consume $1 -vv --time-limit=3600`.
  - `compose.yaml`: serviços `database` (`postgres:16-alpine`) e `mercure` (`dunglas/mercure`, porta `:3000`).

---

## 9. Testes, Fixtures e Pipeline de CI

### Pipeline CI (`.github/workflows/ci.yaml`)
Executa em **todos os branches** com PHP `8.5` contra **MySQL 8** e **PostgreSQL 15**:
1. `composer install` + geração de chaves RSA em `config/jwt/`
2. `vendor/bin/phpcs`
3. `vendor/bin/phpstan`
4. `bin/console lint:yaml config` e `bin/console lint:yaml translations`
5. `bin/console doctrine:migrations:migrate --no-interaction`
6. `bin/console doctrine:fixture:load --no-interaction --purge-exclusions view_atendimentos --purge-exclusions view_atendimentos_codificados`
7. `vendor/bin/phpunit`

### Padrões de Teste (`tests/`)
- `App\DataFixtures\AppFixtures`: cria usuário ativo (`test`/`123456`), inativo (`test_disabled`/`654321`), OAuth2 client (`test_oauth2_client_id`/`test_oauth2_client_secret`) e access token (`test_oauth2_access_token_id`).
- `App\Tests\TestHelper`:
  - `removeTestData($em)` limpa tabelas na ordem correta de FKs (sem tocar em usuários/OAuth das fixtures).
  - `createUnidade`, `createServico`, `createPrioridade`, `createPerfil`, `createLocal`, `createCliente`, `createAgendamento`, `linkServicoUnidade` (cria também `Contador`), `linkServicoUsuario`, `linkUnidadeUsuario`.
  - `generateJwtToken($container)` assina JWT válido com a chave privada de teste para chamadas autenticadas à API.
- `MockClock`: injetado via `$container->set(ClockInterface::class, new MockClock(...))` junto com `$client->disableReboot()` para testes determinísticos de datas, agendamento e fuso horário.

---

## 10. Checklist de Memória Rápida ("Antes de alterar X, lembre-se de Y")

- **Novo campo ou tabela?** → Crie migration compatível com MySQL **e** PostgreSQL; se alterar `AbstractAtendimento`, lembre que `atendimentos`, `historico_atendimentos` e `view_atendimentos` precisam permanecer alinhadas (e `RelationalStorage::acumularAtendimentos()` copia colunas dinamicamente via `DoctrineHelper::getEntityColumns()`!).
- **Alterou regra de atendimento?** → Faça em `AtendimentoService` para não pular eventos (`Pre*` / `Ticket*`), Mercure, Webhooks e cálculo de tempos.
- **Trabalhando com datas/horas?** → Injete `ClockInterface`, salve/compare em UTC, converta para `$unidade->getDateTimeZone()` apenas na saída/validação de agendamento local.
- **Criou novo repositório ou serviço compartilhado?** → Crie/implemente a interface de `novosga/core` e registre o alias em `config/services.yaml`.
- **Adicionou nova entidade soft-deletable?** → Implemente `SoftDeletableEntityInterface`, use `SoftDeletableEntityTrait` na entidade e `SoftDeleteTrait` no repositório (e filtre `deletedAt IS NULL` em queries DQL manuais).
- **Novo texto na UI ou erro de API?** → Use chave de tradução em `translations/messages.*.xlf`, nunca string hardcoded.
- **Rodando fixtures localmente?** → Sempre inclua `--purge-exclusions=view_atendimentos --purge-exclusions=view_atendimentos_codificados`.
- **Rodou testes e quer garantir aprovação no CI?** → Execute `vendor/bin/phpcs`, `vendor/bin/phpstan`, `bin/console lint:yaml config`, `bin/console lint:yaml translations` e `vendor/bin/phpunit`.
