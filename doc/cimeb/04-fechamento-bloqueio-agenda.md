# 04 — Configuração de Fechamento e Bloqueio de Agenda

> **Status**: Requisitos refinados e validados

## 1. Visão Geral

Disponibilizar uma tela dedicada (**Fechar Agenda**) para coordenadores e administradores bloquearem períodos futuros da agenda — por **dia inteiro** ou por **turno específico**, na **unidade atual** ou em **todas as unidades** — evitando novos agendamentos em feriados, pontos facultativos, inventários, manutenções ou eventos imprevistos.

---

## 2. Referência Visual

- **Protótipo HTML**: [`screen/fechamento_de_agenda.html`](screen/fechamento_de_agenda.html)
- **Design System**: [`design_system.md`](design_system.md)

---

## 3. Requisitos Funcionais

### RF-04.1 — Cadastro de Novo Fechamento
Formulário **"Novo Fechamento"** à esquerda da tela com os campos:
1. **Unidade abrangida** *(decisão validada)*:
   - `Unidade atual` (padrão) **ou** **`Todas as unidades`** (para feriados nacionais/estaduais e recessos institucionais — disponível para perfis com permissão global / `ROLE_ADMIN`).
2. **Serviço abrangido**:
   - `Todos os serviços` (padrão) **ou** serviço específico (disponível quando selecionada uma unidade específica ou serviço global).
3. **Período (Intervalo de Datas)**:
   - `De (data inicial)` e `Até (data final)` — obrigatório `data_final >= data_inicial`.
   - Feedback automático da duração (`1 dia` ou `N dias consecutivos`).
4. **Abrangência**:
   - **Dia inteiro**, **ou**
   - **Por turno**: exibe seletor *"Qual turno fechar?"* (`Manhã`, `Tarde`, turnos cadastrados ou `Horário personalizado` com `hora_inicio` e `hora_fim`).
5. **Motivo do fechamento** (obrigatório):
   - `Feriado`
   - `Ponto facultativo`
   - `Inventário`
   - `Outros` → ao selecionar `Outros`, exibe campo obrigatório **"Especifique o motivo"**.
6. **Observação / Descrição curta (opcional)** (ex.: *Recesso de Natal*, *Independência da Bahia*).

### RF-04.2 — Importação de Feriados do Ano *(decisão validada)*
- Disponibilizar botão **"Importar feriados do ano"** na tela de Fechamento de Agenda.
- Fluxo da importação:
  1. Usuário seleciona o **Ano** (ex.: `2026`, `2027`) e o escopo (**Unidade atual** ou **Todas as unidades**).
  2. Sistema apresenta uma lista pré-carregada com os **feriados nacionais** (fixos e móveis: Carnaval, Sexta-Feira Santa, Corpus Christi, etc.) + **feriados estaduais da Bahia** (ex.: *02/07 — Independência da Bahia*) e espaço para feriados municipais configuráveis.
  3. O coordenador revisa os checkboxes (podendo desmarcar ou ajustar observações) e confirma **"Importar selecionados"**.
  4. Feriados já cadastrados para a mesma data/escopo são ignorados automaticamente (idempotência, sem duplicar).
  5. Se algum feriado selecionado colidir com agendamentos já existentes, o sistema destaca o conflito antes de importar (seguindo RF-04.4).

### RF-04.3 — Listagem e Gerenciamento de Fechamentos Programados
À direita da tela, exibir a lista de **Fechamentos Programados**:
- Badge contador de fechamentos ativos (ex.: `4 ativos`).
- Cada card exibe período (`DD/MM/AAAA` ou `DD/MM/AAAA até DD/MM/AAAA`), badge semântico do motivo, escopo de unidade (`Todas as unidades` ou nome da unidade), abrangência (`Dia inteiro` ou `Turno ...`), serviço e observação.
- Ação **"Reabrir"**: executa soft delete (com confirmação e auditoria), restaurando automaticamente a disponibilidade no calendário e na grade.
- Filtro para alternar entre **Ativos/Futuros** e **Histórico (Passados)**.

### RF-04.4 — Bloqueio de Fechamento quando houver Pacientes Já Agendados *(decisão validada — v1)*
- **Regra obrigatória neste momento**: antes de salvar qualquer fechamento (manual ou via importação de feriados), o sistema verifica se existem **agendamentos ativos** no intervalo, unidade(s), serviço(s) e turno/horário selecionados.
- **Caso existam agendamentos ativos**:
  - O sistema **IMPEDE o registro do fechamento**.
  - Exibe um alerta/modal detalhado informando a quantidade exata e a **lista dos pacientes agendados em conflito** (Data, Horário, Serviço, Paciente, CPF, Telefone), com atalho para ir à grade/reagendar ou cancelar esses agendamentos primeiro.
  - Somente após não haver agendamentos ativos no período é que o fechamento é permitido.

> **Nota de Evolução Futura (Backlog — v2: Reagendamento Sinalizado)**
> Em uma versão futura (especialmente após a entrada do Agente WhatsApp/OpenWA da Fase 4), avaliar uma opção controlada (para coordenação/admin) de **permitir fechamento emergencial com pacientes agendados**, onde o sistema:
> 1. Marca automaticamente os agendamentos impactados com status `PENDENTE_REAGENDAMENTO_FECHAMENTO` (sem excluí-los);
> 2. Gera fila prioritária de remarcação para a recepção; e
> 3. Dispara automaticamente via WhatsApp (OpenWA) o aviso do fechamento convidando o paciente a escolher nova data/horário livre.

### RF-04.5 — Efeito Imediato
- Fechamentos ativos bloqueiam instantaneamente novas marcações no Calendário de Dias Livres, na Grade do Dia e na API/Agente WhatsApp (OpenWA).

---

## 4. Modelo de Dados Conceitual

### Entidade `AgendaFechamento` (`agenda_fechamentos`)
- `id` (PK)
- `unidade_id` (FK `unidades`, **`NULL` = Todas as unidades**)
- `servico_id` (FK `servicos`, `NULL` = Todos os serviços)
- `data_inicio` (`DATE`, obrigatório)
- `data_fim` (`DATE`, obrigatório)
- `abrangencia` (Enum: `DIA_INTEIRO`, `TURNO`, `HORARIO_PERSONALIZADO`)
- `turno_id` (FK `agenda_turnos`, nullable)
- `hora_inicio` (`TIME`, nullable)
- `hora_fim` (`TIME`, nullable)
- `motivo_tipo` (Enum: `FERIADO`, `PONTO_FACULTATIVO`, `INVENTARIO`, `OUTROS`)
- `motivo_outros` (`VARCHAR(255)`, obrigatório quando `motivo_tipo = OUTROS`)
- `observacao` (`VARCHAR(255)`, opcional)
- `origem` (Enum: `MANUAL`, `IMPORTACAO_FERIADO`)
- `usuario_criacao_id` (FK `usuarios`)
- `created_at`, `updated_at`, `deleted_at` (Soft Delete)

---

## 5. Critérios de Aceite

- [ ] Permite cadastrar fechamento para 1 dia ou intervalo (`De` até `Até`), impedindo `data_fim < data_inicio`.
- [ ] Permite escolher escopo **Unidade atual** ou **Todas as unidades** (para usuários autorizados).
- [ ] Permite escolher **Dia inteiro** ou **Por turno** (incluindo horário personalizado).
- [ ] Selecionar `Outros` exige preenchimento obrigatório do campo `Especifique o motivo`.
- [ ] Botão **"Importar feriados do ano"** lista feriados nacionais/estaduais do ano escolhido para seleção e importação em lote sem duplicar existentes.
- [ ] Se houver qualquer agendamento ativo no período/escopo, o sistema **bloqueia o fechamento** e exibe a lista de pacientes conflitantes.
- [ ] Clicar em **"Reabrir"** desativa o bloqueio (soft delete) e restaura imediatamente as vagas no calendário e na grade.
