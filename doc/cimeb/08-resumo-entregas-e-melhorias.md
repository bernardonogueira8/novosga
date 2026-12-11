# 08 — Resumo de Entregas, Pendências e Roadmap de Melhorias

> **Atualizado em**: 11/12/2026  
> **Estado da suíte**: `173 testes / 914 assertions OK` • `PHPStan Level 6: 0 erros` • `PHPCS (PSR-12 + Slevomat): 0 erros` • `Lint XLIFF: OK`

---

## 1. O que já foi feito (Entregas Concluídas)

### Ambiente de Desenvolvimento & Documentação
- **`AGENTS.md` e `doc/PROJECT_MEMORY.md`**: guia arquitetural, convenções estritas e memória técnica do projeto.
- **`compose.dev.yaml`**: stack completa para WSL/Dockge (FrankenPHP 1.13 + PHP 8.5 + PostgreSQL 16 + Mailpit + Messenger Worker com `async` e `scheduler_default`, volumes Linux nomeados para `vendor`, `var`, `jwt_keys` e `bundles`).
- **Scripts de Seed e Guia (`doc/COMANDOS_DEV_SEED.md`)**:
  - `cimeb:seed:pacientes`: gera pacientes brasileiros realistas (CPFs válidos, faixas etárias 80+/60–79/18–59 e WhatsApp).
  - `cimeb:seed:agenda-dia`: popula a agenda do dia/data com percentual de ocupação configurável e prioridade automática por idade.

### Fase 1 — Base Modular & Pacientes (CPF)
- **Módulos Extras** (`/admin/modulos-extras/`): ativação por **Unidade específica** ou **Todas as Unidades**; oculta automaticamente os módulos nativos **`novosga.scheduling`** e **`novosga.triage`** quando o Agendamento Detalhado está ativo.
- **Bundle isolado `cimeb.scheduling`** (`CimebDetailedSchedulingBundle`): sem alterações em `vendor/`.
- **Domínio Pacientes (CPF)**: validação matemática de CPF (`CpfNormalizer`, `CpfValidator`), normalização de telefone WhatsApp (`PhoneNormalizer`), cadastro rápido (CPF, Nome, Data de nascimento, Telefone) com sugestão automática de prioridade por idade (60+/80+) e contrato plugável `PacienteLookupProviderInterface` (`Null` + `Http`) para futura API externa de consulta por CPF.

### Fase 2 — Motor de Turnos/Vagas & Fechamento de Agenda
- **Turnos e Vagas** (`/cimeb.scheduling/turnos/`): cadastro flexível por serviço, dias da semana, hora início/fim e total de vagas com divisão automática por bloco horário (`SlotDistributor`), pré-visualização ao vivo e bloqueio de sobreposição.
- **Fechamento de Agenda** (`/cimeb.scheduling/fechamentos/`): por data/período, dia inteiro ou turno/horário, escopo **Unidade atual** ou **Todas as Unidades**, motivos (Feriado, Ponto Facultativo, Inventário, Outros com especificação), **Importação de Feriados Nacionais do Ano** (`HolidayCalendar`) e bloqueio automático quando existem pacientes agendados no período.

### Fase 3 — Operação Hospitalar (UX/UI + Triagem + Atendimento)
- **Calendário de Dias Livres** (`/cimeb.scheduling/calendario/`): visão mensal (horizonte de até 2 anos), KPIs, status por dia, resumo por turno e **Ajustar vagas deste dia** (sem permitir reduzir abaixo dos já agendados).
- **Grade do Dia** (`/cimeb.scheduling/grade/`):
  - Faixas encerradas/fechadas/ocupadas **minimizadas por padrão** (com botão global *Mostrar/Ocultar*).
  - Botão **⚡ Próxima vaga livre (HH:MM)** para seleção automática do próximo horário disponível.
  - **Autocomplete responsivo** de pacientes (abertura ao focar, debounce `120ms`, teclado `↑`/`↓`/`Enter`/`Esc`, cadastro rápido com reset automático).
  - Regras hospitalares: permite mesmo dia em horários não vencidos, bloqueia duplicidade no **mesmo serviço no mesmo dia**, permite **serviços diferentes no mesmo dia**, cancelamento liberando vaga, **Lista de Espera / Encaixe** e atualização em tempo real via **Mercure**.
- **Triagem / Check-in** (`/cimeb.scheduling/triagem/`):
  - Busca por Nome ou CPF + geração de senha em 1 clique com `dataAgendamento` normalizada para o **início do bloco horário em UTC** (ordem de chegada dentro do bloco + prioridade) e tolerância de atraso ajustada para **8 horas (480 min)**.
  - **Exceção: Demanda Espontânea** com autocomplete e **+ Novo paciente** integrado.
  - **Reagendamento / Retorno Automático em 2 cliques** (`+1 mês`, `+2 meses`, `+3 meses` + mini-calendário colorido + seleção automática da data mais próxima + chips **Manhã / Tarde**), decidindo automaticamente pelo status (`pendente` = reagenda liberando hoje; `confirmado` = agenda retorno mantendo hoje).
- **Integração no Atendimento (`/novosga.attendance/`)**:
  - Override limpo do `NovosgaAttendanceBundle` (sem editar `vendor/`) com barra **Retorno rápido (+1m / +2m / +3m)** e modal de 2 cliques acessível a profissionais com permissão apenas em `novosga.attendance` (`/novosga.attendance/retorno/...`), além de atalho na sidebar da Agenda Detalhada.

### Painel TV Hospitalar Integrado (Migrado do `panel-app`)
- **Exibição pública (`/painel/{publicId}`)** com layout 2×2 responsivo (`Plus Jakarta Sans`), badge Normal/Prioridade com troca de paleta e halo animado, **Nome do Paciente**, **Departamento — Local**, **Perfil: Nome do Profissional** (ex.: *Farmacêutico: Bernardo Nogueira*), **Área de Mídia 16:9** (IPTV/HLS `.m3u8` + `hls.js` com *audio ducking*, MP4/WebM, YouTube, iFrame, Slideshow e Avisos offline), 7 sons `.wav`, **Web Speech API (TTS)**, fila sequencial de chamadas, Mercure SSE + fallback polling e **Modo Demo (`?demo=1`)**.
- **Configuração Avançada por Painel** (`/novosga.panel/{id}/avancado`) salva em `paineis_metadata`: 3 presets de cor, 20 seletores Normal/Prioridade, carregador de lista `.m3u/.m3u8` com filtro de canais e testadores de som/voz.

### Fase 3.5 — Reinício Automático de Senhas
- **Admin → Dados** (`/admin/dados`): horário diário global (interpretado no fuso de cada unidade), política híbrida (**arquiva finalizados**, **preserva pendentes `<= 8h`**, **expira pendentes `> 8h`** e **sempre reinicia contadores** para `numero_inicial`), lock de concorrência (`symfony/lock`), idempotência 1x/dia, **Symfony Scheduler** (`App\Schedule`) + comando `novosga:reset:auto`, e tabela de status por unidade.

### Fase 4 — Autoatendimento WhatsApp (OpenWA)
- **Gateway plugável** (`WhatsAppGatewayInterface` + `OpenWaGateway` com modo `dryRun`), **Régua automática D-3 / D-2 / D-1** em janela comercial (`08:00–18:00`) via Messenger `async` + Scheduler (`15 min`) + CLI `cimeb:agendamento:enviar-lembretes`.
- **Bot conversacional** (`WhatsAppBotService`) + **Webhook público** (`POST /webhooks/whatsapp/openwa` com `X-Webhook-Secret`): `1` Confirmar presença, `2` Reagendar autonomamente (troca atômica na grade), `3` Cancelar liberando vaga.
- **Tela de Gestão & Simulador ao vivo** (`/cimeb.scheduling/whatsapp/`): configuração, disparo manual da régua, tabela de logs e simulador de chat WhatsApp.

---

## 2. Pendências para Go-Live (Produção / Infraestrutura)

| # | Item Pendente | Ação Necessária |
|---|---|---|
| 1 | **Instância OpenWA real** | Subir container `@open-wa/wa-automate` na rede Docker (ou apontar URL da instância existente), desmarcar *Modo Simulação (Dry-Run)* em `/cimeb.scheduling/whatsapp/`, configurar `X-Webhook-Secret` e apontar o webhook do OpenWA para `https://<dominio>/webhooks/whatsapp/openwa`. |
| 2 | **API externa de consulta de CPF** | Preencher URL, Header de autenticação e Token em **Admin → Módulos Extras** quando a API do hospital/SUS estiver disponível (o contrato `HttpPacienteLookupProvider` já está pronto). |
| 3 | **Reiniciar Worker com Scheduler** | Executar `docker compose -f compose.dev.yaml up -d worker` para o container `novosga-worker-1` passar a consumir `async scheduler_default` (rodando reinício automático de senhas e lembretes WhatsApp). |
| 4 | **Remover container legado `novosga-panel-dev`** | Após validar o novo Painel nativo integrado (`/painel/{publicId}`), desativar a stack antiga do `panel-app` (Node 14) para liberar memória e porta. |
| 5 | **Configurar Departamentos e Perfis reais** | Vincular cada serviço da unidade ao seu **Departamento** (para aparecer `Departamento — Local` na TV) e revisar os nomes dos **Perfis** (ex.: `Farmacêutico`, `Médico`, `Enfermeiro`) para exibição limpa no Painel. |
| 6 | **Ambiente de Produção (`APP_ENV=prod`)** | Revisar segredos (`APP_SECRET`, `MERCURE_JWT_SECRET`, `OAUTH_PASSPHRASE`), habilitar HTTPS (Caddy/reverse proxy) e rotina de backup automático do PostgreSQL. |
| 7 | **Ajuste visual do Painel TV (Últimas chamadas & Departamento — Local)** | 1) Exibir em **Últimas chamadas** (histórico) as mesmas informações adicionadas ao card principal (**Departamento — Local** e **Perfil: Nome do Profissional**); 2) Reduzir o tamanho da fonte de **`Departamento — Local`** no card principal para melhor equilíbrio visual e evitar cortes em nomes longos. |
| 8 | **Refatoração visual / limpeza da tela Triagem / Check-in** | A tela `/cimeb.scheduling/triagem/` está visualmente poluída com muitos cards e informações simultâneas; simplificar layout, hierarquia visual, filtros (ex.: pendentes vs. já emitidos, bloco atual) e tornar a Demanda Espontânea mais discreta/recolhível. |

---

## 3. Melhorias Sugeridas (Backlog Priorizado)

### Prioridade Alta (Maior ganho operacional imediato)
1. **Reagendamento sinalizado ao fechar agenda (v2 da Fase 2)**:
   - Em vez de apenas bloquear o fechamento quando há pacientes agendados, permitir opção *"Fechar e sinalizar pacientes para reagendamento"*, gerando uma fila de remarcação na recepção e disparando aviso automático via WhatsApp.
2. **Acionamento da Lista de Espera / Encaixe em 1 clique**:
   - Quando uma vaga é liberada (cancelamento na recepção ou via WhatsApp), destacar um alerta na Grade do Dia oferecendo *"Encaixar próximo da lista de espera"* (ou notificar via WhatsApp).
3. **Relatórios & Dashboard Gerencial da Agenda**:
   - Nova aba com indicadores por período/serviço: taxa de comparecimento vs. *no-show*, taxa de confirmação via WhatsApp, ocupação média por turno/horário e exportação CSV/Excel.
4. **Impressão de Comprovante de Agendamento / Retorno**:
   - Botão *"Imprimir comprovante"* (layout térmico 80mm e A4) logo após agendar na Grade, na Triagem ou no Retorno do Atendimento — ideal para pacientes idosos sem WhatsApp.
5. **Reinício automático por Unidade e Dias de Funcionamento (v2 da Fase 3.5)**:
   - Permitir sobrescrever o horário global por unidade e marcar os dias da semana de expediente (ex.: `Seg–Sex`), evitando execuções em domingos/feriados.

### Prioridade Média (Experiência do Paciente & Governança)
6. **Múltiplos pacientes no mesmo número de WhatsApp (LGPD)**:
   - Quando um telefone pertence a mais de um paciente (ex.: responsável legal/filho/idoso), listar os primeiros nomes para escolha e confirmar os 3 primeiros dígitos do CPF ou ano de nascimento antes de reagendar/cancelar.
7. **Contador persistido de reagendamentos (`reagendamentos_count`)**:
   - Persistir em `agendamento_detalhes` quantas vezes o agendamento já foi remarcado para aplicar estritamente o limite `maxReschedules` mesmo após novas sessões de WhatsApp.
8. **Máscaras de entrada e validação instantânea no frontend**:
   - Aplicar máscara automática em tempo real para CPF (`000.000.000-00`) e Telefone (`(71) 99999-9999`) em todos os modais de cadastro rápido.
9. **Agenda por Profissional (opcional por serviço)**:
   - Permitir vincular turnos a um profissional específico (ex.: *Dr. Fulano — Seg/Qua*) quando houver especialidades com agendas nominais.
10. **Vocalização configurável no Painel TV**:
    - Opção na Configuração Avançada do Painel para escolher se a voz (TTS) fala também o **Departamento** e/ou **Nome do Profissional** além do paciente, senha e local.

### Prioridade Técnica (Resiliência & Segurança)
11. **Rate limiting no Webhook WhatsApp e rotas públicas**:
    - Adicionar `symfony/rate-limiter` em `/webhooks/whatsapp/openwa` para proteção contra rajadas ou abuso.
12. **Testes E2E de Navegador (Playwright)**:
    - Suíte automatizada simulando o fluxo real no browser: *Criar Turno → Agendar na Grade → Check-in na Triagem → Chamar no Atendimento → Visualizar no Painel TV → Agendar Retorno +1m*.
13. **Atualizar traduções `en` / `es` das telas CIMEB**:
    - Extrair textos fixos em português dos templates Twig do módulo `cimeb.scheduling` para `CimebDetailedSchedulingBundle.*.xlf` caso o sistema venha a operar em outros idiomas.
