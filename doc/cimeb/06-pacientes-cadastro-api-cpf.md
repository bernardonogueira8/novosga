# 06 — Pacientes: Cadastro Hospitalar e Preparação para API de Consulta por CPF

> **Status**: Requisitos refinados e validados

## 1. Visão Geral e Motivação

No NovoSGA padrão, o cadastro de atendidos chama-se **"Clientes"** (`novosga/customers-bundle`, entidade `App\Entity\Cliente`). No contexto hospitalar do **CIMEB**:
- A terminologia oficial é **"Pacientes"** (conforme [`design_system.md`](design_system.md)).
- O Cartão SUS não é mais utilizado — o identificador único oficial do paciente passa a ser o **CPF**.
- Os 4 campos operacionais essenciais são: **CPF**, **Nome completo**, **Data de nascimento** e **Telefone (WhatsApp)**.
- O sistema já deve nascer **arquiteturalmente preparado para integrar uma API externa de consulta por CPF** (configurada futuramente), permitindo preencher automaticamente os dados do paciente a partir do CPF.

---

## 2. Alinhamento com a Entidade `Cliente` do NovoSGA `v2.4`

A entidade existente [`App\Entity\Cliente`](../src/Entity/Cliente.php) (tabela `clientes`) já possui exatamente a estrutura compatível com os 4 campos essenciais, preservando 100% de compatibilidade com `Atendimento`, `Agendamento`, `PainelSenha` e `novosga/core`:

| Campo de Negócio (Pacientes) | Coluna em `clientes` | Regras / Adaptações Necessárias |
|---|---|---|
| **CPF** | `documento` (`VARCHAR(30)`, `UNIQUE`) | Armazenar apenas 11 dígitos numéricos (sem máscara); validar dígitos verificadores do CPF; exibir formatado (`000.000.000-00`). |
| **Nome completo** | `nome` (`VARCHAR(60)`) | Obrigatório. **Ponto de melhoria**: avaliar ampliar `VARCHAR(60)` → `VARCHAR(150)` via migration para acomodar nomes brasileiros completos sem truncar. |
| **Data de nascimento** | `dt_nascimento` (`DATE`) | Obrigatória no cadastro hospitalar; usada para exibir idade e sugerir automaticamente prioridades legais (`Idoso 60+`, `Superprioridade 80+`). |
| **Telefone (WhatsApp)** | `telefone` (`VARCHAR(25)`) | Armazenar normalizado com DDD (ex.: `5571999999999` ou `71999999999`) e máscara `(71) 99999-9999` na UI para uso direto na régua WhatsApp (`05`). |
| **Campos extras da API futura** | `clientes_metadata` (`ClienteMeta`) | Dados adicionais retornados futuramente pela API de CPF (ex.: nome da mãe, prontuário, endereço, convênio/origem) podem ser armazenados em `clientes_metadata` ou nos campos já existentes (`endereco`, `genero`, `email`, `observacao`). |

---

## 3. Requisitos Funcionais

### RF-06.1 — Terminologia "Pacientes" na Interface
- No novo módulo de Agendamento Detalhado, na busca da Triagem/Recepção e nas traduções institucionais (`translations/messages.pt_BR.xlf` quando o módulo extra estiver ativo), adotar **"Pacientes"** em menus, títulos, rótulos e mensagens.
- Manter compatibilidade interna com `ClienteInterface` / `ClienteRepositoryInterface` e endpoints `/api/clientes`.

### RF-06.2 — Validação e Normalização de Dados
- **CPF**:
  - Aceitar digitação com ou sem pontuação (`000.000.000-00` ou `00000000000`).
  - Validar algoritmo de dígitos verificadores e rejeitar sequências inválidas (`00000000000`, `11111111111`, etc.).
  - Garantir unicidade por CPF (impedindo cadastros duplicados do mesmo paciente).
- **Data de nascimento**:
  - Não permitir datas futuras nem idades absurdas (`> 130 anos`).
  - Calcular idade automaticamente para exibição nos cards de busca e pré-seleção de prioridade (`>= 80` → Superprioridade 80+, `>= 60` → Idoso 60+).
- **Telefone**:
  - Validar formato brasileiro (DDD + 8 ou 9 dígitos) e normalizar para compatibilidade com OpenWA.

### RF-06.3 — Cadastro Rápido sem Sair da Grade
- Modal de **Cadastro rápido de paciente** acessível diretamente da Grade do Dia (`03`) com:
  1. **CPF** (primeiro campo — ao completar 11 dígitos válidos, verifica base local e, se habilitada, dispara a consulta na API externa de CPF).
  2. **Nome completo**
  3. **Data de nascimento**
  4. **Telefone (WhatsApp)**
- Ao salvar, o paciente é persistido em `clientes`, automaticamente selecionado no painel lateral e pronto para confirmar o horário em 1 clique.

### RF-06.4 — Contrato Preparado para API Externa de Consulta por CPF
Mesmo que a API externa seja configurada em um segundo momento, o sistema já deve ser estruturado com:

1. **Interface de Provedor (`PacienteLookupProviderInterface`)**:
   ```php
   interface PacienteLookupProviderInterface
   {
       public function findByCpf(string $cpfDigits): ?PacienteLookupResult;
   }
   ```
   - `PacienteLookupResult` (DTO imutável): `cpf`, `nome`, `dataNascimento`, `telefone`, `email`, `genero`, `endereco`, `extras` (`array<string,mixed>`), `source`.
2. **Implementações plugáveis**:
   - `NullPacienteLookupProvider` (padrão enquanto nenhuma API externa estiver configurada — retorna `null` sem erro).
   - `HttpPacienteLookupProvider` (genérico/configurável em **Módulos Extras → Integração CPF**: URL base com placeholder `{cpf}`, método HTTP, headers/token de autenticação, timeout curto de `3–5s` e mapeamento JSON configurável dos campos `nome`, `data_nascimento`, `telefone`, etc.).
3. **Fluxo de busca inteligente na recepção**:
   1. Operador digita o **CPF** (11 dígitos válidos).
   2. Sistema consulta primeiro o **banco local (`clientes`)** (instantâneo).
   3. Se **não encontrar localmente** e a API externa estiver habilitada:
      - Consulta `PacienteLookupProviderInterface::findByCpf($cpf)` com indicador visual discreto (*"Consultando CPF..."*).
      - Se encontrar: pré-preenche automaticamente os campos do modal de cadastro rápido (permitindo conferência/atualização do telefone antes de salvar localmente).
      - Se a API falhar, der timeout ou não encontrar: exibe aviso suave e permite cadastro manual normal sem travar a recepção!
4. **Atualização / Sincronização opcional**:
   - Botão discreto *"Atualizar dados pelo CPF"* no cadastro do paciente existente (quando a API estiver ativa) para refrescar dados desatualizados sem sobrescrever silenciosamente um telefone atualizado pelo próprio paciente.

---

## 4. Segurança e Privacidade (LGPD)

- Credenciais/tokens da API externa de CPF devem ser configurados via variáveis de ambiente ou armazenados de forma protegida (nunca expostos ao frontend/navegador — a chamada à API externa ocorre **sempre pelo backend Symfony** via `Symfony\Contracts\HttpClient\HttpClientInterface`).
- Registrar em log apenas o evento de consulta (usuário, status HTTP, tempo de resposta), **sem** logar payloads completos com dados pessoais em texto claro.
- Endpoint interno de busca (`GET /.../pacientes/lookup/{cpf}`) protegido por sessão autenticada + role do módulo.

---

## 5. Critérios de Aceite

- [ ] Cadastro e busca de pacientes operam exclusivamente por **CPF** (validado), **Nome**, **Data de nascimento** e **Telefone** (sem Cartão SUS).
- [ ] CPF duplicado é impedido tanto na UI quanto no backend (chave única em `clientes.documento`).
- [ ] Data de nascimento calcula a idade e sugere automaticamente a prioridade adequada (`60+` / `80+`).
- [ ] Existe `PacienteLookupProviderInterface` com `NullPacienteLookupProvider` ativo por padrão e endpoint/serviço preparado para plugar a API externa por CPF sem refatoração do fluxo de tela.
- [ ] Falha ou lentidão da API externa nunca impede o cadastro manual do paciente na recepção.
