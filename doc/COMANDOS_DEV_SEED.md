# Guia de Comandos de Seed e Operação (Dev / QA)

Atalhos rápidos para popular a base de dados de desenvolvimento/testes e operar as rotinas criadas no **NovoSGA CIMEB**.

> **Dica**:
> - No **Linux / WSL**: execute diretamente `docker exec novosga-app-1 ...`
> - No **Windows PowerShell**: prefixe com `wsl`, ex.: `wsl docker exec novosga-app-1 ...`

---

## 1. Popular Pacientes (`cimeb:seed:pacientes`)

Gera pacientes brasileiros realistas na tabela `clientes` com **CPFs matematicamente válidos** (únicos), **telefones WhatsApp normalizados** e **faixas etárias hospitalares** (~20% `80+`, ~25% `60–79`, ~55% `18–59`) para testar autocomplete e sugestão automática de prioridade.

```bash
# Padrão: 50 pacientes com DDD 71
docker exec novosga-app-1 php bin/console cimeb:seed:pacientes

# Quantidade e DDD personalizados (até 5000 por execução)
docker exec novosga-app-1 php bin/console cimeb:seed:pacientes --quantidade=200 --ddd=71
```

**Opções:**
| Opção | Atalho | Padrão | Descrição |
|---|---|---|---|
| `--quantidade` | `-c` | `50` | Quantidade de pacientes a gerar (`1` a `5000`) |
| `--ddd` | — | `71` | DDD de 2 dígitos para os telefones WhatsApp |

---

## 2. Popular Agenda do Dia (`cimeb:seed:agenda-dia`)

Preenche a grade de agendamentos de hoje (ou de qualquer data) usando os pacientes existentes na base e os turnos ativos cadastrados em **Configurar Turnos**, respeitando fechamentos, sem duplicidade no mesmo serviço e atribuindo prioridade automática por idade.

```bash
# Popular 60% das vagas livres de hoje (incluindo horários já passados para testar Check-in na Triagem)
docker exec novosga-app-1 php bin/console cimeb:seed:agenda-dia --ocupacao=60 --incluir-encerrados

# Popular apenas horários ainda livres de hoje (padrão 60%)
docker exec novosga-app-1 php bin/console cimeb:seed:agenda-dia

# Popular uma data específica com 80% de ocupação
docker exec novosga-app-1 php bin/console cimeb:seed:agenda-dia --data=2026-12-14 --ocupacao=80

# Popular apenas uma unidade específica
docker exec novosga-app-1 php bin/console cimeb:seed:agenda-dia --unidade=1 --ocupacao=50
```

**Opções:**
| Opção | Atalho | Padrão | Descrição |
|---|---|---|---|
| `--data` | `-d` | Hoje | Data alvo no formato `YYYY-MM-DD` |
| `--unidade` | `-u` | Todas ativas | ID de uma unidade específica |
| `--ocupacao` | `-o` | `60` | Percentual de ocupação das vagas disponíveis (`1` a `100`) |
| `--incluir-encerrados` | — | Desligado | Inclui horários já passados do dia atual (ideal para testar Triagem/Check-in à tarde) |

---

## 3. Reinício Automático de Senhas (`novosga:reset:auto`)

Executa a rotina da **Fase 3.5** (preserva pendentes `<= 8h`, expira pendentes `> 8h`, arquiva finalizados e zera os contadores para `numero_inicial`).

```bash
# Executa apenas para unidades elegíveis no horário configurado em Admin -> Dados
docker exec novosga-app-1 php bin/console novosga:reset:auto

# Força execução imediata em todas as unidades ativas (ou informe o ID da unidade)
docker exec novosga-app-1 php bin/console novosga:reset:auto --force
docker exec novosga-app-1 php bin/console novosga:reset:auto --force 1
```

---

## 4. Manutenção Rápida do Ambiente Dev

```bash
# Aquecer cache dev (obrigatório após alterar controllers/services/config por causa da stack do FrankenPHP Alpine)
docker exec novosga-app-1 php bin/console cache:warmup --env=dev --no-interaction

# Rodar migrations (dev e test)
docker exec novosga-app-1 php bin/console doctrine:migrations:migrate --no-interaction
docker exec novosga-app-1 php bin/console doctrine:migrations:migrate --no-interaction --env=test

# Subir/reiniciar o worker com Symfony Scheduler (async + scheduler_default)
docker compose -f compose.dev.yaml up -d worker

# Verificação completa de qualidade (estilo, estática e testes)
docker exec novosga-app-1 sh -c 'vendor/bin/phpcs && vendor/bin/phpstan analyse --no-progress && vendor/bin/phpunit'
```
