# AGENTS.md — NovoSGA

> Guidance for AI coding agents working in the **NovoSGA** repository (`novosga/novosga`, branch `v2.4`).
> For deep architectural reference (full entity/table map, REST API catalog, event/webhook/Mercure matrices, and key file index), consult [`doc/PROJECT_MEMORY.md`](doc/PROJECT_MEMORY.md).

---

## 1. Project Overview & Tech Stack

**NovoSGA** is an open-source, modular customer queue management system (Sistema de Gerenciamento de Atendimento) maintained by Mangati and the NovoSGA community.

- **PHP**: `>= 8.5` (enforced via `composer.json` platform `8.5.0` and CI)
- **Framework**: Symfony `7.4.*` (Flex, Runtime, Security, Form, Validator, Serializer, Translation, Messenger, Mailer, Notifier, Clock)
- **ORM / DB**: Doctrine ORM `^3.7`, Doctrine Bundle `^3.3`, Doctrine Migrations `^4.0` — **dual-database support for MySQL 8 and PostgreSQL 15/16**
- **Web Runtime & Real-Time**: FrankenPHP (`1.13-php8.5-alpine` in `Dockerfile`), Caddy + embedded **Mercure** (`symfony/mercure-bundle`, `protocol_version_compatibility 8` in `etc/Caddyfile`)
- **API Auth**: OAuth2 Server (`league/oauth2-server-bundle ^2.0`) with RS256 JWT keys in `config/jwt/`
- **Async Jobs**: Symfony Messenger (`doctrine://default?auto_setup=0` in prod; `in-memory://` in `test`), primarily for async Webhook delivery
- **Frontend**: Server-rendered Twig + Bootstrap 5 (Bootswatch themes in `public/css/themes/`), FontAwesome, Vue.js (`public/js/vue.min.js`), Moment.js, plus Symfony UX (`Stimulus`, `Turbo`, `UX Icons`) in `assets/`. **There is no Node/npm/Webpack/Vite build step.**
- **Quality & Testing**: PHPUnit `^13.4`, PHPStan `^2.1` (Level 6 + `phpstan-doctrine`), PHPCS `^4.0` (PSR-12 + `SlevomatCodingStandard.Namespaces.UnusedUses`)

### Modular Bundle Architecture

Core contracts live in `novosga/core` (`Novosga\*` namespace). This host application implements those contracts (`App\*`) and mounts 9 official NovoSGA feature bundles (registered in `config/bundles.php`):

- `novosga/attendance-bundle` (Atendimento / counter service)
- `novosga/customers-bundle` (Clientes / customers)
- `novosga/monitor-bundle` (Monitor / live queue monitoring)
- `novosga/panel-bundle` (Painel / TV display management)
- `novosga/reports-bundle` (Relatórios / reports)
- `novosga/scheduling-bundle` (Agendamentos / appointments)
- `novosga/settings-bundle` (Configurações / unity settings)
- `novosga/triage-bundle` (Triagem / ticket issuing)
- `novosga/users-bundle` (Usuários / user management)

### Domain Glossary (PT-BR → Concept)

Core domain classes and DB tables use Portuguese names; newer infrastructure classes use English.

| Term | Meaning |
|---|---|
| `Unidade` | Service branch / location (has its own IANA `timezone`) |
| `Servico` | Service type offered (linked to branches via `ServicoUnidade` and to attendants via `ServicoUsuario`) |
| `Prioridade` | Ticket priority (`peso = 0` is normal; `peso > 0` is priority) |
| `Local` | Physical service point type (e.g., Guichê, Sala, Mesa) + `numeroLocal` |
| `Atendimento` | Active ticket / attendance record (`atendimentos` table) |
| `AtendimentoHistorico` | Archived attendance record (`historico_atendimentos` table) |
| `AtendimentoCodificado` | Services actually performed during an attendance |
| `Senha` | Embedded ticket number (`sigla` + `numero`, incremented atomically via `Contador`) |
| `Fila` | Waiting queue (`status = SENHA_EMITIDA`) |
| `Triagem` | Ticket distribution / issuance desk or kiosk |
| `Lotacao` | Assignment linking `Usuario` + `Unidade` + `Perfil` (permission profile) |
| `Perfil` | Role profile listing allowed module keys (mapped to `ROLE_<MODULE_KEY>`) |
| `Painel` / `PainelSenha` | Public TV display (`publicId` UUIDv7) and its called-ticket feed |
| `Agendamento` | Scheduled appointment that converts into an `Atendimento` on confirmation |

---

## 2. Verification & Development Commands

Run these checks before considering any task complete (matches `.github/workflows/ci.yaml`):

```bash
# 1. Code style (PSR-12 + Slevomat UnusedUses)
vendor/bin/phpcs

# 2. Static analysis (PHPStan Level 6 + Doctrine extension)
vendor/bin/phpstan

# 3. YAML validation
bin/console lint:yaml config
bin/console lint:yaml translations

# 4. Full test suite (failOnDeprecation, failOnNotice, failOnWarning are ALL enabled)
vendor/bin/phpunit

# Run a single test file or method
vendor/bin/phpunit tests/Controller/Api/TriagemControllerTest.php
vendor/bin/phpunit --filter testDistribuiSenha
```

### Environment & Database Setup (Local / Test)

```bash
# Install PHP dependencies
composer install

# Generate OAuth2 JWT keys (required for tests & API)
mkdir -p config/jwt
openssl genrsa -out config/jwt/private.pem 2048
openssl rsa -in config/jwt/private.pem -pubout -out config/jwt/public.pem

# Run migrations
bin/console doctrine:migrations:migrate --no-interaction

# Load test fixtures (ALWAYS pass purge exclusions for DB views!)
bin/console doctrine:fixtures:load --no-interaction \
  --purge-exclusions=view_atendimentos \
  --purge-exclusions=view_atendimentos_codificados
```

### Custom NovoSGA CLI Commands

- `bin/console novosga:check` — Validates required env vars (`APP_LANGUAGE`, `DATABASE_URL`, `MERCURE_*`, `OAUTH_*`)
- `bin/console novosga:install` — Runs checks, migrations, and interactive/env-driven initial seed (admin, default unity, priorities, place)
- `bin/console novosga:update` — Runs pending migrations
- `bin/console novosga:reset [unidade] [-s|--seguro]` — Archives attendances to history and resets ticket counters (`--seguro` preserves current day)
- `bin/console messenger:consume async -vv --time-limit=3600` — Consumes async Messenger queue (webhooks, emails, notifications; see `etc/consumer.sh`)

---

## 3. Critical Architectural Rules & Gotchas

Follow these strictly — breaking any of them will cause subtle bugs or CI failures:

### 3.1 Dual-Database Compatibility (MySQL 8 + PostgreSQL 15/16)
- CI runs the full migration, fixture, and PHPUnit suite against **both MySQL and PostgreSQL**.
- Every schema change **must** have a Doctrine migration (`migrations/`). For platform-specific SQL, place `.mysql.sql` and `.postgres.sql` under `migrations/sql/` and branch on `$this->platform instanceof MySQLPlatform` / `PostgreSQLPlatform` (see `migrations/Version20260408103746.php`).
- Low-level transactional operations (ticket counter `FOR UPDATE` locking, history archival, FK handling) belong in `App\Infrastructure\Storage\{RelationalStorage,MySQLStorage,PostgreSQLStorage}`, instantiated via `StorageFactory`.
- Custom cross-DB DQL functions live in `src/Doctrine/Functions/` (`UNIX_TIMESTAMP`, `REGEX_REPLACE`). Do not use raw MySQL-only or Postgres-only functions inside DQL without supporting both platforms.
- Note: In `when@test`, `config/packages/doctrine.yaml` automatically appends `_test%env(default::TEST_TOKEN)%` to the database name.

### 3.2 Timezones & Clock Injection (UTC Storage)
- `config/packages/doctrine.yaml` overrides `datetime` and `datetime_immutable` with `App\Doctrine\Types\UTCDateTimeType` and `UTCDateTimeImmutableType`. **All timestamps in the database are stored in UTC.**
- **Always inject `Psr\Clock\ClockInterface`** (`$this->clock->now()`) instead of calling `new \DateTime()` or `new \DateTimeImmutable()` directly in services, listeners, or storage. Functional tests override `ClockInterface` with `Symfony\Component\Clock\MockClock`.
- Convert datetimes to `$unidade->getDateTimeZone()` only at presentation/serialization boundaries (e.g., `AbstractAtendimento::jsonSerialize()`).

### 3.3 Core Interfaces & Service Wiring
- All domain repositories and services implement `Novosga\Repository\*Interface` and `Novosga\Service\*Interface` from `novosga/core`.
- Keep interface-to-service aliases updated in `config/services.yaml` whenever adding or refactoring shared repositories/services.
- Prefer type-hinting `Novosga\Entity\*Interface`, `Novosga\Service\*Interface`, and `Novosga\Repository\*Interface` in signatures so external bundles stay decoupled.

### 3.4 Module Routing (`RouterLoader`)
- **Do NOT change `config/routes.yaml` to Symfony's `resource: routing.controllers` shorthand.** `App\Loader\RouterLoader` (`config/routes/novosga_modules.yaml`) discovers every bundle implementing `Novosga\Module\ModuleInterface`, imports its `Controller/` attributes, and prefixes all routes with `/{bundle->getKeyName()}` (e.g., `/novosga.attendance/...`).

### 3.5 Active vs. Historical Tables & Read-Only Views
- Active queue records live in `atendimentos`, `atendimentos_codificados`, `atendimentos_metadata`.
- On reset/accumulation (`AtendimentoService::acumularAtendimentos()` -> `RelationalStorage::acumularAtendimentos()`), records move into `historico_atendimentos`, `historico_atendimentos_codificados`, `historico_atendimentos_metadata`, `painel_senha` is cleared, and `contador` resets if active attendances reach 0.
- `ViewAtendimento` (`view_atendimentos`) and `ViewAtendimentoCodificado` (`view_atendimentos_codificados`) are **read-only SQL views** (`#[ORM\Entity(readOnly: true)]`). Never persist/delete them, and always exclude them when purging fixtures.

### 3.6 Soft Delete & Timestamps
- Deleting an entity implementing `SoftDeletableEntityInterface` is intercepted in `App\EventListener\DoctrineListener::onFlush()`, which re-persists the entity and sets `deletedAt = $clock->now()`.
- Repositories for soft-deletable entities use `App\Repository\SoftDeleteTrait` (which filters `deletedAt IS NULL` in `findBy`). Remember to filter `deletedAt IS NULL` manually in custom DQL queries!
- `TimestampableEntityInterface` entities automatically populate `createdAt` / `updatedAt` via `App\EventListener\TimestampableEntityListener` (requires `#[ORM\EntityListeners([TimestampableEntityListener::class])]` on the entity).

### 3.7 Security, Roles & Single Web Session
- **Firewalls (`config/packages/security.yaml`)**:
  - `oauth_token`: `^/api/token$` (public OAuth2 token endpoint)
  - `api`: `^/(api|\w+\.\w+/api)` (stateless OAuth2 Bearer JWT — covers both core API and module APIs)
  - `main`: stateful form login using `UserProvider`, `UserChecker`, `LoginFormAuthenticator`
- **Public / Admin routes**: `/login` and `/painel` are `PUBLIC_ACCESS`; `/admin` requires `ROLE_ADMIN`.
- **OAuth2**: `enable_password_grant` is `false` outside `test` env; `allow_plaintext_secrets` is `false`.
- **Module RBAC**: `UserProvider` resolves the user's selected `Unidade` (stored in `UsuarioMeta` under `ATTR_SESSION_UNIDADE`), loads their `Lotacao` -> `Perfil` -> allowed modules, and grants `ROLE_` + `strtoupper(str_replace('.', '_', $module))`. `AccessListener` and `ModuleAccessVoter` enforce module access.
- **Single-session enforcement**: `UserSessionIdSubscriber` saves the PHP session ID on web login (skipping `OAuth2Token`), and `SessionListener` invalidates mismatched sessions on subsequent web requests.

### 3.8 Event-Driven Ticket Lifecycle, Mercure & Webhooks
- `AtendimentoService` is the single source of truth for ticket state transitions (`distribuiSenha`, `chamarAtendimento`, `chamarSenha`, `iniciarAtendimento`, `naoCompareceu`, `redirecionar`, `transferir`, `cancelar`, `reativar`, `encerrar`, `acumularAtendimentos`).
- Every transition dispatches `Novosga\Event\Pre*Event` before persistence and post `Novosga\Event\Ticket*Event` after persistence, then notifies real-time subscribers via `MercureService`.
- `WebhookSubscriber` listens to all 10 `Ticket*Event`s, maps them to `App\Types\WebhookEvent`, and dispatches `SendWebhookMessage` to Messenger `async` -> `SendWebhookMessageHandler` -> `WebhookService` -> `WebhookDispatcher` (HTTP POST with `x-webhook-event` header).
- Queue ordering in `FilaService` is decoupled through `QueueOrderingEvent` -> `QueueOrderingSubscriber` -> `DefaultQueueOrderingService` (respecting `QueueSettings` and `TicketPrioritySwapService`, which tracks consecutive priority calls via `TicketSubscriber`).

### 3.9 API & Error Response Contracts
- API controllers under `src/Controller/Api/` extend `ApiControllerBase` or `ApiCrudController` (with `Actions\{Get,Find,Post,Put,Delete}Trait`) and validate JSON inputs via Symfony `#[MapRequestPayload]` DTOs (`src/Dto/`).
- `JsonExceptionListener` formats exceptions differently by context:
  - **API requests** (`^/(api|\w+\.\w+/api)`): `{ "code": int, "error": string|array, "detail": ?string }`
  - **Web JSON requests** (`Content-Type: application/json`): `Novosga\Http\Envelope`
- `CorsListener` handles preflight `OPTIONS` and CORS headers (`Authorization, Content-type, X-Hash`) for API requests.

---

## 4. Coding Standards & Conventions

- **Strict types & license header**: Start PHP files with `declare(strict_types=1);` and the standard NovoSGA MIT file docblock header.
- **Formatting**: PSR-12, 4-space indentation, LF line endings, UTF-8 (`.editorconfig`), no unused `use` statements (`SlevomatCodingStandard.Namespaces.UnusedUses`, checked in annotations too).
- **Static typing (PHPStan Level 6)**:
  - Explicit parameter types and return types on all methods.
  - Provide PHPDoc generic annotations (`@template`, `@extends`, `@return array<string,mixed>`, `@param string[]`, `Collection<int, ...>`) wherever arrays, generics, or repositories are used.
- **Validation**:
  - Legacy core entities (`Local`, `Lotacao`, `Perfil`, `Servico`, `Unidade`, `Usuario`) have YAML validation constraints in `config/validation/*.yml`.
  - Newer DTOs (`src/Dto/*`) and entities use Symfony Validator PHP attributes.
- **Internationalization (i18n)**:
  - Never hardcode user-facing strings in PHP or Twig. Use translation keys with `$translator->trans()` / `|trans`.
  - Translation catalogs live in `translations/messages.{en,en_US,es,es_AR,pt_BR,pt_PT}.xlf` (default locale `APP_LANGUAGE=pt_BR`). Update at least `pt_BR`, `en`, and `es` when adding new keys.
- **Settings & Metadata Pattern**:
  - Application-wide settings (`AppearanceSettings`, `BehaviorSettings`, `QueueSettings`) and per-entity settings (e.g., `PainelSettings`, `UserBehaviorSettings`) are serialized as JSON into `metadata` / `*_metadata` tables via Symfony Serializer (`NormalizerInterface` / `DenormalizerInterface`). See `ApplicationSettingsService` and `PainelService`.
- **Versioning**:
  - Do not manually edit `version` in `config/services.yaml` (`# x-release-please-version`) or `CHANGELOG.md` unless specifically doing a release task.

---

## 5. Testing Conventions

- **Functional API / Web Tests** extend `Symfony\Bundle\FrameworkBundle\Test\WebTestCase` (see `tests/Controller/Api/TriagemControllerTest.php`):
  - Inject `MockClock` into the test container (`$container->set(ClockInterface::class, new MockClock(...))`).
  - Call `$client->disableReboot()` when keeping the mocked container/EM across requests.
  - Clean database state with `TestHelper::removeTestData($this->em)` in `setUp()`.
  - Create entities using `TestHelper::create*()` and `TestHelper::link*()` helpers.
  - Generate Bearer tokens for API requests via `TestHelper::generateJwtToken(static::getContainer())` (uses `AppFixtures` OAuth2 client/token).
- **Unit Tests** live alongside functional tests under `tests/Service/`, `tests/Entity/`, `tests/EventSubscriber/`.
- **Strict PHPUnit**: Warnings, notices, and deprecations fail the test run (`phpunit.dist.xml`). Never suppress deprecations; fix root causes.

---

## 6. Security & Hygiene

- Never commit `.env.local`, `.env.*.local`, `config/jwt/*.pem`, credentials, or real database dumps.
- Keep controller actions thin; put business rules in `src/Service/*`.
- Never bypass `AtendimentoService` to mutate ticket status directly in controllers (doing so skips lifecycle events, Mercure notifications, webhooks, and timing calculations).
- **FrankenPHP on Alpine (`musl`) dev stack limit**: Worker threads in `mangati/frankenphp:1.13-php8.5-alpine` have a small ~128 KB C stack (`83504 bytes` effective in PHP 8.5). Whenever `config/`, `bundles.php`, or service/listener definitions change in `APP_ENV=dev`, run `php bin/console cache:warmup --env=dev` via CLI (8 MB main thread stack) so FrankenPHP serves from the compiled container instead of recompiling inside a worker thread.
- Keep changes minimal, focused, and covered by tests.
