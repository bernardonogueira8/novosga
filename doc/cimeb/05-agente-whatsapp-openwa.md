# 05 — Agente de Autoatendimento e Confirmação via WhatsApp (OpenWA)

## 1. Visão Geral

Criar um agente de autoatendimento no **WhatsApp** integrado à nova Grade de Agendamento do NovoSGA para reduzir faltas (*no-show*) e desafogar a recepção hospitalar.

O agente atua em dois grandes eixos:
1. **Régua proativa de confirmação/lembretes**: envio automático de mensagens **3 dias, 2 dias e 1 dia antes** do atendimento agendado.
2. **Autoatendimento de reagendamento**: caso o paciente clique/responda **"Reagendar"**, o agente consulta em tempo real as vagas livres na grade do NovoSGA (respeitando turnos e fechamentos de agenda), apresenta opções disponíveis e realiza a troca de horário automaticamente.

---

## 2. Arquitetura Proposta (OpenWA + NovoSGA)

> **Recomendação de Analista/Arquiteto**: O usuário citou **OpenWA** (`@open-wa/wa-automate`). Como bibliotecas não oficiais de WhatsApp Web podem mudar de API ou sofrer bloqueios de sessão, devemos implementar no NovoSGA uma **interface de provedor (`WhatsAppGatewayInterface`)** com adaptador inicial para **OpenWA** (rodando como microserviço/container Docker separado na mesma rede do `compose.dev.yaml`). Assim, se no futuro o hospital migrar para Evolution API, WPPConnect ou WhatsApp Business Cloud API (Meta), basta trocar o adaptador sem reescrever nenhuma regra de negócio.

### Fluxo de Integração
```text
[NovoSGA Scheduler / Cron]
        │  (enfileira lembretes D-3, D-2, D-1)
        ▼
[Symfony Messenger - Worker async]
        │  (HTTP POST com idempotência + retry)
        ▼
[Serviço OpenWA (Container Docker)]  ◄────►  [WhatsApp do Paciente]
        │  (Webhook de resposta / clique)
        ▼
[NovoSGA API / Webhook Receiver]
        │  (valida sessão, consulta grade, confirma ou reagenda)
        ▼
[Grade de Agendamento + Mercure (atualiza recepção em tempo real)]
```

---

## 3. Requisitos Funcionais

### RF-05.1 — Régua Automática de Lembretes (D-3, D-2 e D-1)
- Um comando agendado (ex.: `bin/console cimeb:agendamento:enviar-lembretes`, executado periodicamente via cron/scheduler) identifica agendamentos futuros cuja data esteja a **3 dias**, **2 dias** ou **1 dia** de distância (no fuso horário da `Unidade`).
- Cada disparo é enfileirado no **Symfony Messenger (`async`)** com **chave de idempotência** (`agendamento_id + marco [D3|D2|D1]`) para garantir que o paciente nunca receba mensagens duplicadas em caso de retry.
- **Conteúdo da mensagem**:
  - Saudação institucional (ex.: *CIMEB — Lembrete de Agendamento*).
  - Nome do paciente (primeiro nome ou nome completo), Serviço/Especialidade, Data (`DD/MM/AAAA`), Horário (`HH:MM`) e Unidade.
  - Opções claras de ação (botões interativos se suportado pela sessão OpenWA, **com fallback obrigatório para resposta numérica** `1 - Confirmar presença`, `2 - Reagendar`, `3 - Cancelar`, pois botões nativos frequentemente deixam de funcionar em conectores não oficiais de WhatsApp Web!).
- **Regra inteligente da régua**:
  - Se o paciente já **confirmou presença** no D-3 → não repetir pedido de confirmação no D-2; enviar apenas um lembrete curto no D-1 (*"Lembramos que seu atendimento confirmado é amanhã às HH:MM"*).
  - Se o paciente **reagendou** → recalcular automaticamente os disparos D-3/D-2/D-1 para a nova data.
  - Se o paciente **cancelou** → encerrar disparos para aquele agendamento.

### RF-05.2 — Confirmação de Presença
- Ao responder `1` / `Confirmar`:
  - Atualiza o agendamento para `status_confirmacao = CONFIRMADO_PACIENTE` com timestamp.
  - Notifica a Grade do Dia via Mercure (exibindo selo visual *"Confirmado via WhatsApp"* na recepção).
  - Responde ao paciente confirmando e informando orientações básicas (ex.: levar documento com foto/CPF e chegar com 15 min de antecedência).

### RF-05.3 — Fluxo Autônomo de Reagendamento
Ao responder `2` / `Reagendar`:
1. **Validações prévias**:
   - Verificar se o agendamento ainda está dentro da janela permitida para reagendamento (ex.: não permitir reagendar faltando menos de `X` horas para o atendimento, ou já após o horário).
   - Verificar se não excedeu o limite máximo de reagendamentos permitidos (ex.: máx. 2 vezes).
2. **Consulta de Dias Livres**:
   - O agente consulta a API interna da nova Grade de Agendamento para o **mesmo Serviço e Unidade**, respeitando turnos ativos e **Fechamentos de Agenda** (`04`).
   - Apresenta ao paciente os próximos **N dias livres** (ex.: 5 próximas datas com vaga, numeradas de 1 a 5 + opção *"Ver mais datas"*).
3. **Escolha do Horário**:
   - Após o paciente escolher o dia, o agente lista os **horários/blocos livres** disponíveis naquele dia (ex.: `1 - 08:15`, `2 - 09:00`, `3 - 14:30`).
4. **Confirmação e Troca Atômica**:
   - Exibe resumo do novo agendamento e pede confirmação final (`1 - Sim, confirmar troca` / `2 - Escolher outro horário`).
   - Ao confirmar, executa transação atômica no NovoSGA: **reserva nova vaga** + **libera vaga anterior** (evitando perda da vaga atual caso a nova vaga tenha acabado de ser ocupada por outro paciente!).
   - Se a vaga escolhida acabou de ser ocupada durante a conversa, informa educadamente e oferece novamente os horários livres daquele dia.
   - Envia comprovante atualizado ao paciente e atualiza a tela da recepção via Mercure.

### RF-05.4 — Fluxo de Cancelamento (Recomendado)
- Ao responder `3` / `Cancelar`, solicita confirmação explícita (`1 - Sim, cancelar` / `2 - Voltar`), libera a vaga imediatamente na grade (podendo acionar lista de espera) e registra `status_confirmacao = CANCELADO_PACIENTE`.

### RF-05.5 — Painel de Monitoramento e Controle (Admin / Recepção)
- Tela ou aba de configuração em **Módulos Extras → WhatsApp (OpenWA)**:
  - URL da instância OpenWA, API Key/Token e status de conexão.
  - Ativar/desativar disparos automáticos, configurar janela horária de envio (ex.: enviar apenas entre `08:00` e `18:00`, nunca de madrugada!) e editar templates das mensagens.
  - Log de mensagens enviadas/recebidas por agendamento (status: `ENFILEIRADO`, `ENVIADO`, `FALHA`, `RESPONDIDO`).

---

## 4. Segurança, Privacidade (LGPD) e Resiliência

- **Proteção de Dados (LGPD)**:
  - Não expor dados clínicos sensíveis nem CPF completo nas mensagens proativas.
  - Caso o mesmo número de telefone esteja vinculado a mais de um paciente (ex.: mãe agendando para filho/idoso), listar apenas os primeiros nomes/iniciais para escolher qual agendamento deseja gerenciar, ou pedir confirmação dos 3 primeiros dígitos do CPF / data de nascimento antes de alterar a agenda.
- **Janela de Envio e Rate Limiting**:
  - Respeitar horário comercial (ex.: `08:00–18:00`) e espaçamento entre disparos (*throttling*) para reduzir risco de bloqueio de número no WhatsApp Web/OpenWA.
- **Timeout de Conversa**:
  - Sessões conversacionais expiram após `15–30 minutos` de inatividade; nenhuma vaga fica "travada" enquanto o paciente pensa — a validação de disponibilidade ocorre novamente no momento exato da confirmação.
- **Auditoria**:
  - Registrar todas as interações (envios, respostas, reagendamentos e erros) em tabelas de log (`whatsapp_mensagens_log` e `whatsapp_sessoes`).

---

## 5. Modelo de Dados Conceitual

1. **`WhatsAppNotificacao` (`agenda_whatsapp_notificacoes`)**:
   - `id`, `agendamento_id`, `tipo` (`LEMBRETE_D3`, `LEMBRETE_D2`, `LEMBRETE_D1`, `AVISO_FECHAMENTO`, `CONFIRMACAO_REAGENDAMENTO`)
   - `telefone`, `status` (`PENDENTE`, `ENVIADO`, `FALHA`), `tentativas`, `payload_resposta`, `enviado_em`, `created_at`
   - Índice único `(agendamento_id, tipo)` para idempotência (reiniciado se gerar novo agendamento ou versão de reagendamento).
2. **`WhatsAppSessao` (`agenda_whatsapp_sessoes`)** — Máquina de estados da conversa:
   - `id`, `telefone`, `agendamento_id`, `estado` (`AGUARDANDO_ACAO`, `ESCOLHENDO_DIA`, `ESCOLHENDO_HORARIO`, `CONFIRMANDO_TROCA`), `contexto_json`, `expira_em`, `updated_at`.

---

## 6. Critérios de Aceite

- [ ] Sistema enfileira e envia lembretes automáticos em D-3, D-2 e D-1 dentro do horário comercial configurado, sem duplicidade.
- [ ] Paciente consegue confirmar presença via resposta simples no WhatsApp e o status aparece imediatamente na Grade do Dia.
- [ ] Paciente consegue reagendar de forma autônoma escolhendo apenas dias/horários realmente livres (respeitando turnos e fechamentos).
- [ ] Troca de horário é atômica: nunca deixa o paciente sem agendamento caso a nova vaga seja ocupada simultaneamente.
- [ ] Falhas temporárias do serviço OpenWA não derrubam o NovoSGA e seguem política de retry do Symfony Messenger.
- [ ] Integração é isolada atrás de `WhatsAppGatewayInterface`, permitindo trocar OpenWA no futuro com baixo impacto.

---

## 7. Questões em Aberto para Validação

1. **Comportamento da régua após confirmação**: Se o paciente confirmar presença já no **D-3**, devemos enviar apenas um lembrete informativo no **D-1** (sem perguntar novamente) ou parar todos os envios?
2. **Limites de reagendamento**: Quantas vezes um paciente pode reagendar pelo WhatsApp (ex.: 1 ou 2 vezes) e qual a antecedência mínima (ex.: até 12h ou 24h antes)?
3. **Múltiplos pacientes no mesmo WhatsApp**: No hospital é comum familiares usarem o mesmo telefone — devemos permitir que o paciente escolha qual agendamento (pelo primeiro nome) e valide com data de nascimento?
4. **Provedor WhatsApp**: Deseja subir o **OpenWA** como serviço adicional no nosso `compose.dev.yaml` quando chegarmos na Fase 4, ou você já possui uma instância OpenWA rodando no Linux/Dockge?
5. **Cancelamento via WhatsApp**: Além de *Confirmar* e *Reagendar*, deseja oferecer também a opção *Cancelar agendamento* no bot?
