# Índice de Ideias e Requisitos — NovoSGA CIMEB (`doc/cimeb/`)

> Hub central de análise de requisitos, design system e referências visuais para a evolução do **NovoSGA** no contexto hospitalar (**CIMEB**).
> Identificador oficial de paciente: **CPF** (Cartão SUS descontinuado).

---

## Mapa de Documentos

| # | Documento | Tema / Ideia | Status |
|---|---|---|---|
| DS | [`design_system.md`](design_system.md) | Design System **CIMEB Agendamento** (cores, tipografia, espaçamentos, tom de voz e componentes — atualizado para CPF) | Definido |
| 01 | [`01-modulos-extras-configuracao.md`](01-modulos-extras-configuracao.md) | Opção **Módulos Extras** em `/admin` (por Unidade ou Todas), bundle local isolado e ocultação automática do módulo de agendamento nativo | Validado |
| 02 | [`02-grade-agendamento-automatica-turnos.md`](02-grade-agendamento-automatica-turnos.md) | Grade automática por Serviço/Turno (contínuo sem pausa por padrão + flexível para múltiplos turnos, até 2 anos, mesmo dia não vencido, ordem de chegada no bloco, sem duplicidade no mesmo serviço) | Validado |
| 03 | [`03-ux-ui-agendamento-hospitalar.md`](03-ux-ui-agendamento-hospitalar.md) | UX/UI hospitalar: Calendário de Dias Livres, Grade do Dia, múltiplas prioridades, cadastro rápido (4 campos) e Check-in/Senha em 1 clique na Triagem | Validado |
| 04 | [`04-fechamento-bloqueio-agenda.md`](04-fechamento-bloqueio-agenda.md) | Fechamento de Agenda (Unidade atual ou Todas, importar feriados do ano, bloqueio se houver pacientes agendados + nota futura de reagendamento sinalizado) | Validado |
| 05 | [`05-agente-whatsapp-openwa.md`](05-agente-whatsapp-openwa.md) | Agente de autoatendimento WhatsApp (OpenWA): lembretes D-3/D-2/D-1, confirmação e reagendamento autônomo na grade | Concluído (Fase 4) |
| 06 | [`06-pacientes-cadastro-api-cpf.md`](06-pacientes-cadastro-api-cpf.md) | Módulo/domínio **Pacientes** (CPF, Nome, Data de nascimento, Telefone) + arquitetura preparada para API externa de consulta por CPF | Validado |
| 07 | [`07-reinicio-automatico-senhas.md`](07-reinicio-automatico-senhas.md) | Reinício automático de senhas em Admin → Dados (global, preserva pendentes `<= 8h`, limpa `> 8h`, nota v2 por unidade/dias) | Concluído (Fase 3.5) |
| 08 | [`08-resumo-entregas-e-melhorias.md`](08-resumo-entregas-e-melhorias.md) | **Resumo Geral de Entregas, Pendências de Go-Live e Backlog de Melhorias** | Referência |
| P1 | [`plan-fase-1-modulos-extras-pacientes.md`](plan-fase-1-modulos-extras-pacientes.md) | **Plano Técnico da Fase 1**: Módulos Extras, Bundle `cimeb.scheduling`, Pacientes (CPF) e contrato da API externa | Concluído |
| P2 | [`plan-fase-2-turnos-fechamentos.md`](plan-fase-2-turnos-fechamentos.md) | **Plano Técnico da Fase 2**: Motor de Turnos/Vagas (`SlotDistributor`), Fechamento de Agenda com bloqueio de conflitos e Importação de Feriados | Concluído |
| P3 | [`plan-fase-3-operacao-hospitalar.md`](plan-fase-3-operacao-hospitalar.md) | **Plano Técnico da Fase 3**: Calendário de Dias Livres, Grade do Dia, Triagem/Check-in 1-clique com ordem por bloco, Lista de Espera e Mercure | Concluído |

---

## Referências Visuais (`doc/cimeb/screen/`)

| Arquivo | Descrição | Vinculado a |
|---|---|---|
| [`screen/Captura de tela 2026-12-11 115438.png`](screen/Captura%20de%20tela%202026-12-11%20115438.png) | Referência visual do Painel de Chamadas CIMEB (azul `#00689D`, prioridade `#BA1A1A`) | `design_system.md`, `03` |
| [`screen/calend_rio_de_dias_livres.html`](screen/calend_rio_de_dias_livres.html) | Protótipo interativo: Calendário mensal de dias livres + KPIs + resumo do dia por turno | `03` |
| [`screen/grade_de_hor_rios_e_busca_de_paciente.html`](screen/grade_de_hor_rios_e_busca_de_paciente.html) | Protótipo interativo: Grade horária automática + busca de paciente + cadastro rápido + encaixe/espera *(atualizar labels SUS → CPF e prioridades múltiplas na implementação)* | `02`, `03`, `06` |
| [`screen/configura_o_de_turno_e_vagas.html`](screen/configura_o_de_turno_e_vagas.html) | Protótipo interativo: Configuração de Turno e Vagas com divisão automática e pré-visualização ao vivo | `02` |
| [`screen/fechamento_de_agenda.html`](screen/fechamento_de_agenda.html) | Protótipo interativo: Cadastro de fechamento + lista de fechamentos ativos *(incluir seletor de Unidade/Todas e botão Importar Feriados do Ano)* | `04` |

---

## Sequência Sugerida de Entrega (Fases)

1. **Fase 1 — Base Modular & Pacientes** *(Concluída)*: `01` (Módulos Extras por Unidade/Todas + bundle local + ocultação automática do agendamento nativo) + `06` (Pacientes com CPF/Nome/Nascimento/Telefone + contrato `PacienteLookupProviderInterface`).
2. **Fase 2 — Motor de Grade & Fechamentos** *(Concluída)*: `02` (Turnos/Vagas com divisão automática por hora + sem sobreposição) + `04` (Fechamento de Agenda com escopo Unidade/Todas, importação de feriados e bloqueio quando houver agendados).
3. **Fase 3 — Operação Hospitalar (UX/UI + Triagem)** *(Concluída)*: `03` (Calendário de Dias Livres + Grade do Dia + múltiplas prioridades com sugestão por idade + Busca por Nome/CPF na Triagem gerando senha em 1 clique com ordem de chegada no bloco).
4. **Fase 3.5 — Reinício Automático de Senhas** *(Concluída)*: `07` (Admin → Dados, Symfony Scheduler + `novosga:reset:auto`, preservando pendentes `<= 8h` e limpando `> 8h` — prepara o Scheduler para a Fase 4).
5. **Fase 4 — Autoatendimento WhatsApp** *(Concluída)*: `05` (OpenWA via `WhatsAppGatewayInterface`, régua D-3/D-2/D-1, confirmação, reagendamento autônomo atômico, cancelamento e simulador integrado).
