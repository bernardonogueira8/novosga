# Plano Técnico — Fase 2: Motor de Turnos/Vagas & Fechamento de Agenda

> **Baseado em**: [`02`](02-grade-agendamento-automatica-turnos.md) (RF-02.1, 02.2, 02.4) e [`04`](04-fechamento-bloqueio-agenda.md) (RF-04.1 a 04.5)
> **Premissa**: a Fase 1.5 (`07`, reinício automático de senhas) **não** entra aqui; fica para depois da resposta às perguntas do doc 07.

## 1. Escopo

**Dentro**
1. **Turnos & Vagas** (`/cimeb.scheduling/turnos`): cadastro por Unidade + Serviço (nome, dias da semana, hora início/fim, total de vagas, sala opcional, ativo), com **pré-visualização ao vivo** da divisão por hora e **bloqueio de turnos sobrepostos** no mesmo serviço/dia.
2. **Algoritmo de divisão** (`SlotDistributor`, classe pura): `base = floor(total/horas)`, resto distribuído nas primeiras horas, passo `floor(60/vagas)` minutos.
3. **Fechamento de Agenda** (`/cimeb.scheduling/fechamentos`): unidade atual ou todas, serviço (um/todos), período, abrangência (dia inteiro / turno / horário personalizado), motivo (Feriado, Ponto facultativo, Inventário, Outros + texto obrigatório), listagem e **Reabrir** (soft delete).
4. **Regra v1 do doc 04**: se existir agendamento ativo (`situacao = agendado`) no recorte, o fechamento é **impedido** e a tela lista os pacientes em conflito.
5. **Importar feriados do ano**: feriados nacionais (fixos + móveis calculados a partir da Páscoa) e estadual da Bahia (02/07), seleção em lote, idempotente.
6. **API de consulta para a Fase 3**: `FechamentoService::isClosed(...)` e `AgendaTurnoService::slotsFor(turno)`.

**Fora**: ajuste pontual por dia (`agenda_excecoes_diarias`), calendário/grade do dia, check-in (Fase 3); WhatsApp (Fase 4).

## 2. Decisões técnicas

| Tema | Decisão |
|---|---|
| Entidades | `App\Entity\AgendaTurno` e `App\Entity\AgendaFechamento` em `src/Entity` (mapeamento `App` já existente), com `Timestampable` + `SoftDeletable`. |
| Migration | Única, via **Schema API** do DBAL (sem SQL cru) → portável MySQL 8 / PostgreSQL 16. |
| Horas | v1 aceita apenas **horas cheias** (como no protótipo `configura_o_de_turno_e_vagas.html`). |
| Dias da semana | JSON com números ISO (1=seg … 7=dom). |
| Fechamento "todas as unidades" | `unidade_id = NULL`; somente `ROLE_ADMIN`. |
| Conflito de agendamentos | Consulta em `AgendamentoRepository` por data, unidade, serviço e, quando aplicável, faixa de hora. |
| CSRF | Token stateful `cimeb_scheduling` em todos os POST de tela. |
| Textos | Domínio de tradução `CimebDetailedSchedulingBundle`. |
| Feriados | `HolidayCalendar` puro (algoritmo de Meeus para a Páscoa), sem dependência externa. |

## 3. Arquivos

**Novos**: `migrations/Version20261211120000.php`, `src/Entity/AgendaTurno.php`, `src/Entity/AgendaFechamento.php`, `src/Repository/AgendaTurnoRepository.php`, `src/Repository/AgendaFechamentoRepository.php`, `Module/DetailedScheduling/Service/{SlotDistributor,AgendaTurnoService,FechamentoService,HolidayCalendar}.php`, `Module/DetailedScheduling/Exception/FechamentoConflictException.php`, `Module/DetailedScheduling/Controller/{TurnoController,FechamentoController}.php`, templates `cimeb_scheduling/{turnos,fechamentos}.html.twig`, testes.

**Alterados**: `AgendamentoRepository` (consulta de conflitos), `cimeb_scheduling/base.html.twig` (ativar links *Configurar Turnos* e *Fechar Agenda*), traduções do bundle.

## 4. Ordem de execução
1. Algoritmo + testes → 2. Migration/entidades/repositórios → 3. Serviços de turno e fechamento (+ feriados) → 4. Controllers/telas → 5. Testes funcionais + `phpcs`, `phpstan`, `phpunit` + `cache:warmup`.
