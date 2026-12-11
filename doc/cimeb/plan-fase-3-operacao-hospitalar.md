# Plano Técnico — Fase 3: Operação Hospitalar (Calendário, Grade do Dia, Encaixe & Check-in na Triagem)

> **Baseado em**: [`02`](02-grade-agendamento-automatica-turnos.md) e [`03`](03-ux-ui-agendamento-hospitalar.md)
> **Design System & Protótipos**: [`design_system.md`](design_system.md), [`calend_rio_de_dias_livres.html`](screen/calend_rio_de_dias_livres.html), [`grade_de_hor_rios_e_busca_de_paciente.html`](screen/grade_de_hor_rios_e_busca_de_paciente.html)

## 1. Escopo da Fase 3

1. **Novas Tabelas & Entidades (Dual-DB MySQL 8 + PostgreSQL 16)**:
   - `agendamento_detalhes` (`AgendamentoDetalhe`): satélite 1:1 de `agendamentos` (sem alterar a tabela nativa `agendamentos`), armazenando `turno_id`, `bloco_hora`, `prioridade_id`, `tipo_origem` (`AGENDADO`, `ENCAIXE`, `DEMANDA_ESPONTANEA`), `canal_origem` (`RECEPCAO`, `WHATSAPP`, `API`), `status_confirmacao` (`PENDENTE`, `CONFIRMADO_PACIENTE`, `REAGENDADO`, `CANCELADO`, `CHECKIN_REALIZADO`), `atendimento_id` (quando check-in gera senha), `observacao`, `usuario_criacao_id`.
   - `agenda_excecoes_diarias` (`AgendaExcecaoDiaria`): ajuste pontual de capacidade para um dia/turno específico (*"Ajustar vagas deste dia"*), impedindo reduzir abaixo do já agendado.
   - `agenda_lista_espera` (`AgendaListaEspera`): encaixe / lista de espera quando o turno estiver lotado.
2. **Motor de Disponibilidade e Operações (`AgendaGradeService`)**:
   - **Calendário mensal**: calcula dias abertos, total de vagas livres, próximo horário livre e status diário (`livre`, `poucas`, `lotado`, `fechado`, `sem_turno`, `encerrado`) até **2 anos à frente**.
   - **Grade do Dia**: agrupa vagas por bloco horário, bloqueia horários já vencidos no dia atual e bloqueia horários cobertos por `FechamentoService::isClosed()`.
   - **Agendar vaga (1 clique)**: valida CPF/paciente, bloqueia duplicidade do mesmo paciente no **mesmo serviço no mesmo dia** (permitindo serviços diferentes), protege concorrência (transação + checagem de vaga ocupada), cria `Agendamento` + `AgendamentoDetalhe` e publica atualização via **Mercure** (`/unidades/{id}/agenda/{date}`).
   - **Liberar / Cancelar**: marca `Agendamento::situacao = 'cancelado'` + `AgendamentoDetalhe::statusConfirmacao = 'CANCELADO'`, liberando a vaga imediatamente.
   - **Check-in / Gerar Senha na Recepção/Triagem**: busca agendados do dia por **Nome ou CPF**, emite senha em 1 clique via `AtendimentoService::distribuiSenha()` (normalizando `dataAgendamento` para o início do bloco horário para garantir **ordem de chegada dentro do bloco** + prioridade) e suporta exceção de **Demanda Espontânea** quando habilitada em Módulos Extras.
3. **Telas no App Shell CIMEB**:
   - **Dias Livres** (`/cimeb.scheduling/calendario/`): KPIs mensais, filtros de Serviço e Turno, calendário mensal interativo + painel lateral de resumo do dia + modal/ação *"Ajustar vagas deste dia"*.
   - **Grade do Dia** (`/cimeb.scheduling/grade/`): blocos horários, seleção de vaga livre, painel lateral com busca instantânea por Nome/CPF, modal de cadastro rápido (4 campos), seletor dinâmico de **múltiplas prioridades** com pré-seleção automática por idade (`60+`/`80+`), botão *"Confirmar horário"*, modal **Encaixe / Lista de espera** e atualização em tempo real via **Mercure**.
   - **Triagem / Check-in** (`/cimeb.scheduling/triagem/`): busca de agendados do dia por Nome ou CPF + botão **"Gerar Senha"** em 1 clique (com ajuste opcional de prioridade e exceção de demanda espontânea).
