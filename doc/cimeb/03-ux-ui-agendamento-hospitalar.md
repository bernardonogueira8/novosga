# 03 — UX/UI Hospitalar: Calendário de Dias Livres, Grade do Dia, Busca de Paciente e Check-in na Triagem

> **Status**: Requisitos refinados e validados

## 1. Visão Geral

Entregar uma experiência clínica moderna, de alta legibilidade e operação em poucos cliques para equipes de recepção hospitalar (**CIMEB**), separando de forma limpa os dois momentos da recepção:
1. **Momento de Agendamento (Módulo Agendamento Detalhado)**: visualizar dias livres no calendário → abrir a grade do dia → clicar na vaga livre → buscar paciente por **Nome ou CPF** (ou cadastrar rapidamente) → escolher a **Prioridade** → confirmar o horário.
2. **Momento de Chegada / Check-in (Tela de Triagem na Recepção)**: quando o paciente chega no dia do atendimento, o recepcionista busca o paciente agendado por **Nome ou CPF** na tela de Triagem/Recepção e, **com 1 clique**, gera a senha na fila do NovoSGA.

---

## 2. Referências Visuais e Design System

- **Design System oficial**: [`design_system.md`](design_system.md) — **CIMEB Agendamento**:
  - Paleta institucional: `#004F79` / `#00689D` (primário), `#F7F9FE` (superfície), `#FFFFFF` (cartões), `#146C2E` (livre/sucesso), `#8C4F00` (poucas vagas/alerta), `#BA1A1A` (prioridade/erro).
  - Tipografia: **Red Hat Text** (títulos, horários, KPIs com `tabular-nums`), **Instrument Sans** (formulários, nomes, ações), **Source Code Pro** (CPF, códigos).
  - Terminologia obrigatória: **Paciente**, **Vaga**, **Horário**, **Turno**, **Serviço/Especialidade** e **Prioridade** (sem usar "cliente", "slot" ou "Cartão SUS").
- **Protótipos HTML** *(nota: ajustar referências de "Cartão SUS" nos HTMLs para **CPF** durante a implementação)*:
  - Tela 1: [`screen/calend_rio_de_dias_livres.html`](screen/calend_rio_de_dias_livres.html)
  - Tela 2: [`screen/grade_de_hor_rios_e_busca_de_paciente.html`](screen/grade_de_hor_rios_e_busca_de_paciente.html)
  - Tela 3: [`screen/configura_o_de_turno_e_vagas.html`](screen/configura_o_de_turno_e_vagas.html)
  - Tela 4: [`screen/fechamento_de_agenda.html`](screen/fechamento_de_agenda.html)
- **Identidade do Painel CIMEB**: [`screen/Captura de tela 2026-12-11 115438.png`](screen/Captura%20de%20tela%202026-12-11%20115438.png).

---

## 3. Arquitetura de Navegação (App Shell)

Layout desktop (`1280px+`) em **App Shell** dedicado:
- **Sidebar fixa (`256px`)**:
  - Marca institucional (**CIMEB • Agendamento**).
  - Menu principal: **Dias Livres**, **Grade do Dia**, **Configurar Turnos**, **Fechar Agenda** (e atalho para **Pacientes** / retorno ao shell principal do NovoSGA).
  - Rodapé: unidade/guichê ativo e data corrente.
- **Header superior (`64px`)**: título da tela, badge de contexto e usuário logado.

---

## 4. Especificação Funcional por Tela

### 4.1 Tela 1 — Calendário de Dias Livres (`calend_rio_de_dias_livres.html`)
- **Faixa de KPIs (3 cartões)**:
  1. **Dias com vagas livres** no mês.
  2. **Total de vagas disponíveis** no mês.
  3. **Próximo atendimento livre** (clicável para abrir direto a grade).
- **Barra de Filtros e Legenda**:
  - Filtros de **Serviço** e **Turno**.
  - Legenda semântica: `Vagas livres` (verde), `Poucas vagas` (âmbar), `Lotado` (neutro), `Fechado` (bloqueio de agenda com motivo), `Sem turno` e `Encerrado`.
- **Grade Mensal (8 col) + Resumo do Dia (4 col)**:
  - Navegação de mês (até **2 anos à frente**) + botão `Hoje`.
  - Painel lateral mostra disponibilidade por turno, avisos de fechamento e CTAs *"Abrir grade de horários"* e *"Ajustar vagas deste dia"*.

### 4.2 Tela 2 — Grade de Horários e Busca de Paciente (`grade_de_hor_rios_e_busca_de_paciente.html`)
- **Barra de Contexto**: navegação de data (`< DD/MM/AAAA >`), seletor rápido de **Serviço** e **Turno**, metadados do turno, badge de vagas livres e botão **Encaixe / Espera**.
- **Coluna Esquerda (8 col) — Grade Horária Automática**:
  - Blocos por hora (`08:00 – 09:00`, `09:00 – 10:00`, ...) com contador de vagas livres na faixa.
  - **Vaga Livre**: exibe horário (`08:45 • Vaga 04`), badge `Livre`; ao clicar, entra em estado `Selecionado` e foca a busca de paciente à direita. Horários já vencidos no dia atual ficam desabilitados visualmente (`Horário encerrado`).
  - **Vaga Ocupada**: exibe horário, badge da prioridade/status (`Agendado`, `Confirmado Zap`, `Presente` + número da senha se já fez check-in), nome do paciente, **CPF** formatado (`000.000.000-00` em fonte monoespaçada) e ações rápidas (`Liberar`, `Reagendar`).
- **Coluna Direita (4 col) — Busca em 1 Clique e Confirmação**:
  - Cabeçalho com vaga selecionada (`09:15 • Vaga 02`).
  - Campo de busca instantânea por **Nome ou CPF** (consultando base local de Pacientes e, ao digitar um CPF válido não encontrado localmente, preparado para acionar a API externa — ver [`06-pacientes-cadastro-api-cpf.md`](06-pacientes-cadastro-api-cpf.md)).
  - Botão **"+ Novo paciente"** → modal **Cadastro rápido de paciente** *(decisão validada)* com os 4 campos essenciais:
    1. **CPF** (obrigatório, com validação de dígitos e gatilho para API de consulta futura)
    2. **Nome completo** (obrigatório)
    3. **Data de nascimento** (obrigatório — calcula idade e sugere prioridade automaticamente)
    4. **Telefone (WhatsApp)** (obrigatório/recomendado para régua OpenWA)
  - Lista de resultados exibindo Nome, badge de prioridade sugerida/aplicada, **CPF** e idade.
  - **Seletor de Prioridade** *(decisão validada — múltiplas prioridades)*:
    - Em vez de um checkbox binário simples, exibir seletor/chips com todas as prioridades ativas cadastradas no NovoSGA (`Normal`, `Idoso 60+`, `Superprioridade 80+`, `Gestante`, `PCD`, etc.).
    - **Pré-seleção inteligente**: ao selecionar um paciente, se a data de nascimento indicar `>= 80 anos` ou `>= 60 anos`, pré-selecionar automaticamente a prioridade correspondente cadastrada (permitindo ao recepcionista alterar para Gestante, PCD ou outra prioridade antes de confirmar).
  - CTA primário: **"Confirmar horário (HH:MM)"**.

### 4.3 Tela de Recepção / Triagem — Busca de Agendado e Geração de Senha em 1 Clique *(decisão validada)*
- **Fluxo de chegada do paciente na recepção**:
  - Na tela de **Triagem / Recepção**, disponibilizar uma busca destacada de **Pacientes Agendados do Dia** por **Nome ou CPF**.
  - Ao localizar o paciente, exibir seus agendamentos do dia (pode haver mais de um se forem serviços diferentes!), mostrando:
    - Serviço, Bloco/Horário agendado (ex.: `08:00 – 09:00`), Prioridade pré-definida (ajustável na hora se necessário) e Status (`Aguardando chegada` / `Confirmado WhatsApp` / `Senha já emitida`).
  - **Com 1 clique no botão "Gerar Senha" (Check-in)**:
    - Valida tolerância de atraso configurada no NovoSGA (`appointmentConfirmationDelay`).
    - Aciona `AtendimentoService::distribuiSenha()` vinculando o `Agendamento`, gravando `dataAgendamento` no início do bloco horário (para garantir ordem de chegada dentro do bloco), atualizando status para `CONFIRMADO` / `CHECKIN_REALIZADO`, imprimindo/exibindo o ticket e atualizando Monitor, Atendimento e Grade do Dia via Mercure.
  - **Exceção — Demanda Espontânea**: se o paciente não possuir agendamento no dia, a tela deixa claro o aviso *"Sem agendamento para hoje"* e oferece (apenas para perfis autorizados) o botão secundário **"Emitir por Demanda Espontânea / Encaixe"**.

---

## 5. Requisitos Não-Funcionais de UI e Integração Técnica

- **Isolamento de CSS**: Layout próprio do módulo (estendendo `templates/skeleton.html.twig`) com os tokens do `design_system.md`, sem colidir com o Bootstrap 5 das demais telas do NovoSGA.
- **Tempo Real (Mercure)**: Publicar eventos em `/unidades/{id}/agenda/{data}` a cada agendamento, liberação, reagendamento ou geração de senha na triagem.
- **Ergonomia de Balcão**: Navegação rápida por teclado (`Enter` na busca por CPF/Nome → confirmar), alto contraste (WCAG AA) e `tabular-nums` em todos os números.

---

## 6. Critérios de Aceite

- [ ] Nenhuma tela ou formulário exibe referência a "Cartão SUS" ou "Cliente" — toda a UI usa **CPF** e **Paciente**.
- [ ] Cadastro rápido na grade inclui **CPF**, **Nome completo**, **Data de nascimento** e **Telefone (WhatsApp)**.
- [ ] Seletor de prioridade carrega dinamicamente todas as prioridades ativas do NovoSGA e sugere automaticamente 60+ / 80+ com base na data de nascimento.
- [ ] Na tela de Triagem/Recepção, buscar o paciente por Nome ou CPF permite gerar a senha do agendamento do dia em **1 clique**, respeitando o bloco horário e a prioridade.
- [ ] Atualizações de vagas e check-ins sincronizam em tempo real entre guichês via Mercure.
