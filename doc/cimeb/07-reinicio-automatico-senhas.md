# 07 — Reinício Automático da Numeração de Senhas (Horário Configurável)

> **Status**: Requisitos refinados e validados

## 1. Visão Geral

Hoje o reinício da numeração de senhas é **manual**: o admin clica em *Acumular atendimentos* em `/admin/dados` (`AdminController::acumularAtendimentos`) ou executa `bin/console novosga:reset` (`ResetCommand`). Se ninguém executar, as senhas do dia anterior permanecem na fila e o contador não volta ao número inicial.

**Solução**: permitir configurar em **Admin → Dados** um **horário diário global** (ex.: `00:00`, interpretado no fuso horário de cada unidade) em que o sistema executa automaticamente o arquivamento e o reinício dos contadores, preservando apenas atendimentos pendentes recentes (`<= 8h`).

---

## 2. Base Técnica Existente

| Peça | Papel |
|---|---|
| `ResetCommand` (`novosga:reset [unidade] [--seguro]`) | Chama `AtendimentoService::acumularAtendimentos(null, $unidade, $ateData)`. |
| `AtendimentoService::acumularAtendimentos()` | Dispara `PreTicketsResetEvent` → `RelationalStorage::acumularAtendimentos()` → `TicketsResetEvent` → notifica fila via Mercure. |
| `RelationalStorage::acumularAtendimentos()` | Copia `atendimentos` (+ codificados + metadata) para `historico_*`, limpa `painel_senha` e hoje só reinicia `contador` se `atendimentos` ficar vazia (será estendido para suportar a regra de preservação de pendentes `< 8h`). |
| Worker (`compose.dev.yaml`) | Hoje consome Messenger (`async`). Receberá `symfony/scheduler` nesta entrega (também reutilizado na Fase 4 — WhatsApp). |

---

## 3. Requisitos Funcionais *(decisões validadas)*

### RF-07.1 — Configuração em **Admin → Dados** (`/admin/dados`)
Nova seção na tela **Admin → Dados** (recurso nativo do núcleo, protegido por `ROLE_ADMIN`) com:
- **Ativar reinício automático** (liga/desliga).
- **Horário diário global** (`HH:MM`, padrão `00:00`, aplicado todos os dias na v1).
- **Prazo máximo para preservar pendentes** (padrão **8 horas**, configurável opcionalmente).
- Painel de status exibindo **última execução** por unidade (data/hora, status, total arquivado, pendentes preservados) e **próxima execução prevista**.
- Botão **"Executar agora"** (mantém compatibilidade com o fluxo manual atual).

### RF-07.2 — Fuso Horário por Unidade
- O horário global é interpretado no **timezone de cada `Unidade`** (`Unidade::getDateTimeZone()`), sempre via `Psr\Clock\ClockInterface`.
- Persistência em banco permanece em **UTC** (padrão do projeto).

### RF-07.3 — Execução Confiável e Idempotente
- Rotina acionada via **Symfony Scheduler** a cada minuto (e também executável via comando CLI `bin/console novosga:reset:auto`).
- Para cada unidade ativa: verifica se já passou do horário configurado hoje (no fuso da unidade) e se ainda não houve execução bem-sucedida na data local atual.
- Registra `ultima_execucao_data` por unidade (`unidades_metadata`, namespace `novosga.ticket_reset`) garantindo execução **no máximo 1x/dia por unidade** e **recuperação automática** caso o servidor estivesse desligado na virada.
- Lock de concorrência para evitar execução simultânea com múltiplos workers; falha em uma unidade não bloqueia as demais.

### RF-07.4 — Política para Senhas Pendentes na Virada *(decisão validada)*
Regra híbrida na hora do reinício automático:
1. **Atendimentos finalizados** (`ATENDIMENTO_ENCERRADO`, `NAO_COMPARECEU`, `SENHA_CANCELADA`, `ERRO_TRIAGEM`): sempre arquivados no histórico (`historico_atendimentos`).
2. **Atendimentos pendentes recentes (`<= 8 horas` desde `dt_cheg`)** (`SENHA_EMITIDA`, `CHAMADO_PELA_MESA`, `ATENDIMENTO_INICIADO`): **preservados** ativos na tabela `atendimentos` para não interromper atendimentos em curso na madrugada.
3. **Atendimentos pendentes antigos (`> 8 horas` desde `dt_cheg`)**: **removidos/arquivados** (expirados) para eliminar "senhas fantasmas" esquecidas na fila.
4. **Reinício dos contadores (`contador`)**: os contadores de senhas voltam ao `numero_inicial` na virada **mesmo quando houver pendentes recentes preservados**, limpando também `painel_senha` dos atendimentos arquivados.

### RF-07.5 — Efeitos Colaterais e Integrações
- Dispara `PreTicketsResetEvent` / `TicketsResetEvent` e notifica via `MercureService::notificaFilaUnidade()`.
- Agendamentos (`agendamentos`) **não** são afetados pelo reinício de senhas.

---

## 4. Nota de Evolução Futura (Backlog — v2: Horário e Dias de Funcionamento por Unidade)

> **Ideia registrada para v2**:
> Permitir que cada **Unidade** configure individualmente:
> 1. **Seu próprio horário de reinício automático** (sobrescrevendo o horário global quando necessário, ex.: unidades 24h vs. ambulatórios diurnos); e
> 2. **Seus dias de funcionamento** (ex.: `Seg–Sex` ou `Seg–Sáb`), fazendo o reinício automático rodar **apenas nos dias em que a unidade opera** (evitando execuções desnecessárias em domingos/dias sem expediente).

---

## 5. Encaixe no Roadmap *(definido)*

- **Quando implementar**: como **Fase 3.5**, logo após a **Fase 3** (Calendário + Grade do Dia + Check-in na Triagem) e **antes da Fase 4** (WhatsApp / OpenWA).
- **Justificativa**:
  1. Prioriza fechar primeiro o fluxo hospitalar completo na recepção (Fase 3).
  2. Introduz e valida o `symfony/scheduler` no `worker` com uma rotina simples e controlada, deixando a base de agendamento recorrente pronta para a régua D-3/D-2/D-1 da Fase 4.

---

## 6. Modelo de Dados Conceitual

Sem tabela nova — reutiliza `metadata` e `unidades_metadata`:
- `metadata` (`novosga.ticket_reset` / `settings`): `enabled` (`bool`), `time` (`HH:MM`), `pendingMaxAgeHours` (`int`, padrão `8`).
- `unidades_metadata` (`novosga.ticket_reset` / `last_run`): `date` (`Y-m-d` local), `executedAt` (UTC ISO), `archivedCount`, `expiredPendingCount`, `preservedPendingCount`, `status`, `error`.

---

## 7. Critérios de Aceite

- [ ] Configurável em **Admin → Dados** (`ROLE_ADMIN`): ativar/desativar e horário `HH:MM`.
- [ ] Executa automaticamente 1x/dia por unidade no horário local (via Symfony Scheduler + comando `novosga:reset:auto`).
- [ ] Preserva senhas pendentes com `<= 8h` de espera/atendimento e arquiva/limpa pendentes com `> 8h`.
- [ ] Reinicia contadores (`contador`) para `numero_inicial` mesmo quando há pendentes recentes preservados.
- [ ] Recupera execução perdida se o servidor estiver fora no horário configurado.
- [ ] Dispara eventos de reset e atualiza fila/painel via Mercure.
- [ ] Testes automatizados com `MockClock` cobrindo fuso horário, regra de `<= 8h` vs `> 8h`, idempotência e isolamento entre unidades.
