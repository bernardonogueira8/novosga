# 02 — Grade Automática de Agendamento por Serviço e Turno

> **Status**: Requisitos refinados e validados

## 1. Visão Geral

Substituir o agendamento "livre" (onde o operador digita manualmente data e hora sem controle de capacidade) por um **motor de grade automática** baseado em **Serviço + Turno + Vagas**, desenhado para o fluxo hospitalar.

O coordenador configura os parâmetros do turno (**hora de início**, **hora de término** e **quantidade de vagas**) e o sistema gera automaticamente a grade de horários distribuída por hora (*X vagas por hora*), permitindo agendamentos rápidos, flexíveis e sem sobreposição indevida.

---

## 2. Referências Visuais e de Domínio

- **Design System**: [`design_system.md`](design_system.md) (terminologia obrigatória: *Paciente*, *Vaga*, *Horário*, *Turno*, *Serviço/Especialidade*, *Prioridade*; identificação por **CPF**).
- **Protótipo de Configuração de Turno e Vagas**: [`screen/configura_o_de_turno_e_vagas.html`](screen/configura_o_de_turno_e_vagas.html) (formulário *Regras do Turno* com Serviço, Início/Final do turno, Número total de vagas, Dias da semana + painel direito **Pré-visualização da Grade por Hora** em tempo real).
- **Protótipo da Grade do Dia**: [`screen/grade_de_hor_rios_e_busca_de_paciente.html`](screen/grade_de_hor_rios_e_busca_de_paciente.html) (blocos horários `08:00 – 09:00`, `09:00 – 10:00`, `10:00 – 11:00` com `4 vagas/hora`).
- **Protótipo do Calendário**: [`screen/calend_rio_de_dias_livres.html`](screen/calend_rio_de_dias_livres.html) (resumo por turno: *Manhã 08:00–12:00* e *Tarde 13:00–17:00* + ação *Ajustar vagas deste dia*).

---

## 3. Requisitos Funcionais

### RF-02.1 — Configuração de Turnos e Vagas por Serviço ("Configurar Turnos")
- O coordenador deve poder configurar regras de turno vinculadas a uma **Unidade** e um **Serviço** (`ServicoUnidade`):
  - **Nome do Turno**: ex.: `Manhã`, `Tarde`, `Noite` ou personalizado.
  - **Dias da Semana ativos**: seleção múltipla (`Seg`, `Ter`, `Qua`, `Qui`, `Sex`, `Sáb`, `Dom`).
  - **Hora de início** e **Hora de término** (ex.: `08:00` até `12:00`).
  - **Número total de vagas no turno**: o sistema calcula e exibe em tempo real `X vagas por hora (~Y min por vaga)` (ou permite ajuste direto sincronizado).
  - **Pré-visualização em tempo real (lado direito da tela)**: exibe instantaneamente os blocos horários e os chips de horários gerados (`08:00`, `08:15`, `08:30`, `08:45`).
  - **Operação contínua por padrão (sem pausa)** *(decisão validada)*: o hospital opera de forma contínua (sem intervalo de almoço obrigatório, ex.: `08:00–17:00` em um único turno contínuo). O modelo mantém **flexibilidade** para cadastrar tanto 1 turno contínuo quanto múltiplos turnos no mesmo serviço/dia (caso algum serviço tenha capacidades ou horários diferentes por período ou dia da semana), listando os turnos salvos do serviço para edição/desativação e validando ausência de sobreposição de horários no mesmo dia da semana.
  - **Local / Sala padrão** (opcional, para exibição na grade, ex.: *Sala 03*).
  - **Status Ativo/Inativo** e vigência opcional.

### RF-02.2 — Algoritmo de Divisão Automática por Hora
Dado um turno com `hora_inicio`, `hora_fim` e `total_vagas`:
1. Calcular a duração em horas (`hours = hora_fim - hora_inicio`).
2. Dividir o número total de vagas pelos blocos horários:
   - `base = floor(total_vagas / hours)`
   - `resto = total_vagas % hours`
   - As primeiras `resto` horas recebem `base + 1` vagas; as demais recebem `base` vagas.
   - Exemplo exato: `08:00–12:00` (4h) com `16 vagas` → **4 vagas/hora** → `:00`, `:15`, `:30`, `:45`.
   - Exemplo com resto: `08:00–12:00` (4h) com `10 vagas` → `08h: 3 vagas`, `09h: 3 vagas`, `10h: 2 vagas`, `11h: 2 vagas`.
3. Dentro de cada bloco horário com `count` vagas, o intervalo de exibição sugerido é `step = floor(60 / count)` minutos (`:00`, `:15`, `:30`, `:45` para 4 vagas; `:00`, `:20`, `:40` para 3 vagas).

### RF-02.3 — Regras de Horizonte, Mesmo Dia, Duplicidade e Ordem de Chamada *(decisões validadas)*
- **Horizonte máximo de agendamento**: sem restrição curta — permitir agendamento de até **2 anos** no futuro.
- **Agendamento para o próprio dia**: **permitido**, apenas para vagas livres em **horários/blocos ainda não vencidos** (considerando o relógio no fuso horário da `Unidade`).
- **Múltiplos agendamentos do mesmo paciente (CPF) no mesmo dia**:
  - **Permitido** para **serviços diferentes** no mesmo dia.
  - **Proibido** para o **mesmo serviço** no mesmo dia (enquanto houver agendamento ativo/não cancelado para aquele paciente + serviço + data).
- **Ordem de chamada na fila — Ordem de chegada dentro do bloco horário**:
  - Pacientes agendados no mesmo bloco horário (ex.: bloco `08:00–09:00`) são chamados por **ordem de chegada (check-in)** dentro daquele bloco, respeitando as regras de prioridade cadastradas no NovoSGA.
  - *Nota técnica para o NovoSGA*: ao emitir a senha no check-in (`AtendimentoService::distribuiSenha()`), gravar `dataAgendamento` com o **início do bloco horário** (ex.: `08:00:00`, convertido para UTC), permitindo que `DefaultQueueOrderingService` ordene por `(dataAgendamento ASC, prioridade DESC, dataChegada ASC)` — garantindo que o bloco `08:00` tenha precedência sobre `09:00`, e dentro do bloco `08:00` valha prioridade + ordem de chegada.

### RF-02.4 — Geração Dinâmica e Ajuste Pontual Diário ("Ajustar vagas deste dia")
- A grade futura é calculada dinamicamente (não gera registros ociosos para 2 anos no banco!), cruzando:
  1. Regras de turno ativas (`agenda_turnos`) para aquele dia da semana.
  2. Ajustes pontuais de capacidade (`agenda_excecoes_diarias`) para aquela data específica.
  3. Bloqueios de agenda (`agenda_fechamentos`, ver [`04-fechamento-bloqueio-agenda.md`](04-fechamento-bloqueio-agenda.md)).
  4. Agendamentos já registrados naquela data/serviço/bloco.
- Não permitir reduzir o total de vagas de um dia/turno abaixo da quantidade de agendamentos ativos já existentes.

### RF-02.5 — Exceções: Encaixe, Lista de Espera e Demanda Espontânea
- **Encaixe / Demanda Espontânea**: registrar atendimento fora da grade regular quando autorizado (com `tipo_origem = ENCAIXE` ou `DEMANDA_ESPONTANEA`) para rastreabilidade em relatórios.
- **Lista de Espera**: registrar paciente aguardando vaga liberada em determinado serviço/data/faixa horária.

---

## 4. Modelo de Dados Conceitual (Integração com NovoSGA)

> Padrão NovoSGA: timestamps em **UTC** (`UTCDateTimeImmutableType`) e `data`/`hora` locais no timezone da `Unidade`.

1. **`AgendaTurno` (`agenda_turnos`)**:
   - `id`, `unidade_id`, `servico_id`, `local_id` (opcional)
   - `nome` (ex.: "Manhã"), `dias_semana` (JSON), `hora_inicio`, `hora_fim`, `total_vagas`, `ativo`
   - `created_at`, `updated_at`, `deleted_at`
2. **`AgendaExcecaoDiaria` (`agenda_excecoes_diarias`)**:
   - `id`, `unidade_id`, `servico_id`, `turno_id`, `data`, `total_vagas_ajustado`, `motivo`, `usuario_id`, `created_at`
3. **Integração com `Agendamento` (`agendamentos`) + tabela satélite `agendamento_detalhes`**:
   - Mantém a entidade `Agendamento` nativa intacta (`data`, `hora`, `situacao`, `cliente_id`, `unidade_id`, `servico_id`, `data_confirmacao`, `oid`).
   - `agendamento_detalhes`: `agendamento_id` (FK unique), `turno_id`, `bloco_hora` (ex.: `08:00`), `prioridade_id`, `tipo_origem` (`AGENDADO`, `ENCAIXE`, `DEMANDA_ESPONTANEA`), `canal_origem` (`RECEPCAO`, `WHATSAPP`, `API`), `status_confirmacao` (`PENDENTE`, `CONFIRMADO_PACIENTE`, `REAGENDADO`, `CANCELADO`, `CHECKIN_REALIZADO`), `observacao`, `usuario_criacao_id`.
4. **`AgendaListaEspera` (`agenda_lista_espera`)**:
   - `id`, `unidade_id`, `servico_id`, `cliente_id`, `data`, `faixa_horaria`, `prioridade_id`, `status`, `observacao`, `created_at`.

---

## 5. Critérios de Aceite

- [ ] Coordenador configura turnos com início, fim, dias da semana e total de vagas por Serviço/Unidade, vendo pré-visualização imediata dos blocos horários.
- [ ] Divisões exatas e com resto distribuem 100% das vagas sem perdas.
- [ ] Sistema aceita agendamentos futuros de até 2 anos e no mesmo dia para blocos ainda não vencidos.
- [ ] Sistema permite agendar o mesmo CPF em serviços diferentes no mesmo dia, mas bloqueia duplicidade no mesmo serviço na mesma data.
- [ ] Controle transacional impede que dois guichês reservem a mesma vaga simultaneamente.
- [ ] Chamada na fila respeita ordem de chegada + prioridade dentro de cada bloco horário.
- [ ] Permite configurar tanto turno contínuo sem pausa (padrão do hospital, ex.: `08:00–17:00`) quanto múltiplos turnos flexíveis sem sobreposição de horários no mesmo serviço/dia, com listagem para editar/desativar.
