# Ponte MCP do Gestor de Finanças

Liga o Claude Desktop ou o Codex ao Gestor. Roda no seu computador, lê os arquivos de uma pasta
autorizada e fala com a API `/api/agente/v1`. Não usa API paga de IA: quem interpreta é o aplicativo
que você já usa.

## Preparar

1. Backend com as migrações aplicadas (`php artisan migrate`) e `FRONTEND_URL` apontando para a tela.
2. Compilar a ponte: `cd mcp && npm install && npm run build`.
3. No Gestor, em **Configurações > Acesso de agentes**, gere um token. Marque "Permitir efetivar" só se
   quiser gravar lançamentos a partir do chat.
4. Salve o token em um arquivo só seu:

   ```bash
   mkdir -p ~/.config/gestor-mcp ~/Documentos/financas
   nano ~/.config/gestor-mcp/token      # cole o token
   chmod 600 ~/.config/gestor-mcp/token
   ```

Para testar na própria máquina use `GESTOR_API_URL=http://127.0.0.1:8000/api/agente/v1`.
Fora do `localhost` a ponte exige HTTPS.

## Claude Desktop

No Linux, `~/.config/Claude/claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "gestor-financas": {
      "command": "node",
      "args": ["/CAMINHO/gestor-financas/mcp/dist/index.js"],
      "env": {
        "GESTOR_API_URL": "https://SEU-DOMINIO/api/agente/v1",
        "GESTOR_TOKEN_ARQUIVO": "/home/VOCE/.config/gestor-mcp/token",
        "GESTOR_PASTA_DOCUMENTOS": "/home/VOCE/Documentos/financas"
      }
    }
  }
}
```

Não marque "permitir sempre" em `gestor_efetivar` nem em `gestor_desfazer`.

## Codex

Em `~/.codex/config.toml`:

```toml
[mcp_servers.gestor_financas]
command = "node"
args = ["/CAMINHO/gestor-financas/mcp/dist/index.js"]
default_tools_approval_mode = "writes"

[mcp_servers.gestor_financas.env]
GESTOR_API_URL = "https://SEU-DOMINIO/api/agente/v1"
GESTOR_TOKEN_ARQUIVO = "/home/VOCE/.config/gestor-mcp/token"
GESTOR_PASTA_DOCUMENTOS = "/home/VOCE/Documentos/financas"

[mcp_servers.gestor_financas.tools.gestor_efetivar]
approval_mode = "prompt"

[mcp_servers.gestor_financas.tools.gestor_desfazer]
approval_mode = "prompt"
```

Entre nos dois aplicativos com a sua conta, não com chave de API, para não gerar cobrança por uso.

## Usar

**Extrato:** coloque o `.ofx` na pasta autorizada e peça "importe o extrato novo no Gestor". Extrato que
você enviou pela tela também serve: o agente o analisa antes de revisar.

**Lançamento avulso:** peça "lance a feira de ontem, 50 reais na conta tal" ou "lance o que está neste
recibo". Dá para lançar despesa, receita, transferência e compra no cartão, à vista ou parcelados.
O documento de origem fica guardado junto do lote.

**Fatura de cartão:** coloque a fatura (PDF, CSV ou XLSX) na pasta autorizada e peça "confira a fatura
de novembro do cartão tal". O agente envia todas as linhas, o Gestor separa o que já estava lançado,
aponta o que só existe no app e compara com o total impresso. Compra parcelada vira a parcela da fatura
mais as seguintes. Se o total não fechar, efetivar exige uma justificativa sua; a diferença fica
registrada na auditoria da fatura.

**Conciliação:** coloque o `.ofx` na pasta autorizada e peça "concilie agosto da conta tal". Ao abrir,
o Gestor já vincula os pares seguros. Para o resto o agente monta propostas (vincular, lançar,
transferir, pagar fatura, adiar, ignorar, manter só no app) e a prévia mostra como ficariam as
pendências e o saldo, sem gravar. O mês só é finalizado se você pedir, sem pendências e com o saldo
batendo; diferença de saldo você justifica na tela da **Conciliação**.

**Recorrências e empréstimos** (lote `CONTRATOS`):

| Pedido | Ações |
|---|---|
| "o aluguel é 1.500 todo dia 5 na conta tal", "minha assinatura no cartão" | criar recorrência (diária, semanal, mensal ou anual; com ou sem valor fixo) |
| "lance as recorrências vencidas", "lance já o aluguel do mês que vem", "a luz deste mês veio 187" | lançar ocorrências: as vencidas ou adiantadas, com valor e situação quando for uma só |
| "o aluguel subiu", "pause a academia", "volte a academia" | editar, pausar, reativar |
| "ligue esses salários antigos à recorrência" | vincular lançamentos que já existem |
| "peguei 10 mil em 12 vezes a 2% ao mês", "emprestei 500 para fulano" | registrar empréstimo (Price, SAC, juros periódicos, pagamento único ou parcelas livres), inclusive contrato antigo com parcelas já pagas |
| "paguei a parcela 3", "paguei só metade", "estorne esse pagamento", "não paguei" | baixar, reverter, registrar como não paga |
| "amortizei 2 mil", "peguei mais mil", "vai terminar em junho", "foi perdoado" | amortizar, aumentar, encerrar prazo aberto, cancelar |
| "corrija a taxa" | refazer as condições (só sem pagamentos) ou editar os dados |
| "quanto fica em 24 vezes?", "e se eu amortizar 3 mil?" | simular, sem gravar |

A prévia aplica tudo de verdade e desfaz em seguida: o que ela mostra (cronograma, próximas datas,
saldos, lançamentos) é o que vai acontecer. Recorrência que começa no passado exige a sua decisão:
lançar as ocorrências atrasadas ou começar de hoje. Desfazer devolve recorrências e empréstimos ao que
eram, e é recusado se algo mudou depois (desfaça primeiro o lote mais novo). Excluir recorrência ou
empréstimo é só pela tela.

Em todos os casos o agente cria um rascunho, aponta o que precisa de revisão e devolve o link. Ele só
grava quando você pedir e o token permitir; também dá para revisar e confirmar pela tela
(**Importar Extrato** ou **Lançamentos do Agente**, onde também ficam os lotes de fatura e de conciliação).

Um lote efetivado pode ser desfeito pelo chat ou pela tela, enquanto os lançamentos não forem
alterados e a fatura deles não tiver pagamento. Extrato OFX e conciliação se desfazem pela tela.

## Navegador e celular (acesso remoto)

Para o claude.ai (web e celular) e o ChatGPT não há ponte nem token em arquivo: o próprio backend
publica um servidor MCP em `https://SEU-DOMINIO/mcp`, com login por OAuth. Ele vem **desligado**.

### Antes de ligar

- HTTPS público na porta 443.
- Senha forte na sua conta: ligar o acesso remoto publica uma tela de login em `/oauth/entrar`. O
  cadastro ainda aceita senha de 3 caracteres.
- Backup do banco antes de rodar as migrações.

### Ligar

1. `composer install` e `php artisan migrate --force`.
2. Gerar as chaves do OAuth: `php artisan passport:keys`. Em hospedagem sem disco persistente (os
   arquivos somem a cada publicação), copie o conteúdo de `storage/oauth-private.key` e
   `storage/oauth-public.key` para `PASSPORT_PRIVATE_KEY` e `PASSPORT_PUBLIC_KEY`. Nunca versione as chaves.
3. No ambiente: `MCP_REMOTO_ATIVO=true`, `APP_URL=https://SEU-DOMINIO`, `FRONTEND_URL` apontando para a
   tela, `SESSION_SECURE_COOKIE=true`.
4. Refazer o cache de configuração e de rotas (`php artisan config:cache && php artisan route:cache`,
   se a hospedagem usar).

### Conectar

No claude.ai, em **Personalizar > Conectores**, adicione um conector personalizado com o endereço
`https://SEU-DOMINIO/mcp` e deixe o registro automático. No ChatGPT, adicione um servidor MCP
personalizado com o mesmo endereço e autenticação OAuth (a disponibilidade depende do plano). Entre
com a conta do Gestor e autorize.

A conexão nasce **sem poder efetivar**. Para liberar ou revogar: **Configurações > Acesso de agentes >
Navegador e celular**.

Só podem se registrar aplicativos que voltam para `claude.ai`, `claude.com`, `chatgpt.com` ou o próprio
computador (`config/mcp.php`).

### Diferenças para o acesso local

O servidor remoto não lê arquivos do computador:

- **Extrato OFX:** envie pela tela **Importar Extrato** (ou abra a conciliação na tela) e peça no chat
  "revise o extrato que enviei".
- **Recibo ou fatura:** anexe na conversa; o agente lê e envia as linhas. O documento original não fica
  guardado no Gestor.

### Manutenção

As ferramentas remotas são geradas a partir da ponte. Depois de mudar `mcp/src/ferramentas.ts` ou as
instruções, rode `npm run exportar` e atualize `app/Support/Mcp/OperacoesRemotas.php` se a ferramenta
for nova.

## O que ainda não faz

Excluir recorrência ou empréstimo, e desvincular lançamento de recorrência: é na tela. Na tela de
revisão, um item de recorrência ou empréstimo pode ser marcado ou desmarcado, mas não editado: peça a
correção no chat.

Limites da conferência de fatura:

- Nenhum leiaute de banco foi validado ainda: quem interpreta as linhas é o agente, e a conferência com o
  total impresso é a proteção contra leitura incompleta.
- Lançamento que só existe no app é apenas apontado; apagar ou mover é na tela.
- Desfazer não vale para lote lançado em fatura que já tem pagamento.

Limites da conciliação:

- Baixar conta pendente (recorrência, parcela, empréstimo) é na tela; depois o agente retoma e vincula.
- Reabrir ou excluir uma conciliação é só na tela.

PDF digitalizado não tem texto: anexe o arquivo na conversa. O PHP do servidor precisa aceitar o tamanho
dos arquivos (`upload_max_filesize` e `post_max_size`).
