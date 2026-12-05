# Guia: usar um agente de IA com o Gestor de Finanças

Este guia explica como ligar o Claude ou o Codex ao Gestor e como pedir a eles que preparem seus lançamentos. Ele cobre o uso no computador e o acesso pelo navegador ou celular.

Written for: quem usa o Gestor no dia a dia e vai configurar um agente pela primeira vez.

## 1. O que o agente faz

O agente lê o que você envia (um extrato, uma fatura, um recibo, um pedido falado) e monta **rascunhos** no Gestor. Ele também confere a fatura contra o total impresso, prepara a conciliação do mês e cuida de recorrências e empréstimos.

Ele **não grava lançamento sozinho**. Um rascunho só vira lançamento quando você confirma, pela tela ou pelo chat (se a permissão estiver liberada).

Você não precisa pagar API de IA: o agente roda no aplicativo que você já assina (Claude ou Codex).

## 2. Antes de começar

Você precisa de:

- uma conta no Gestor com as contas bancárias e os cartões já cadastrados;
- o Claude Desktop ou o Codex instalado no computador, para o uso local;
- ou uma conta no claude.ai ou no ChatGPT, para o uso pelo navegador ou celular.

Cadastre suas **contas** e **cartões** antes. O agente só consegue associar um extrato ou uma fatura a algo que já existe no Gestor.

## 3. Configurar: uso no computador

Esse modo lê arquivos de uma pasta do seu computador. Os arquivos nunca saem da máquina, exceto quando o agente os lê e envia as linhas ao Gestor.

### 3.1 Criar a pasta e o token

1. Crie a pasta onde você guardará os arquivos, por exemplo `~/Documentos/financas`.
2. No Gestor, vá em **Configurações > Acesso de agentes**.
3. Digite um nome para o acesso (por exemplo `Codex do notebook`) e clique em **Gerar token**.
4. **Copie o token na hora.** Ele só aparece uma vez. Ele vale por 90 dias.
5. Salve o token num arquivo só seu:

```bash
mkdir -p ~/.config/gestor-mcp
nano ~/.config/gestor-mcp/token        # cole o token e salve
chmod 600 ~/.config/gestor-mcp/token
```

Não cole o token em conversas, prints ou arquivos versionados.

### 3.2 Escolher o que o agente pode fazer

No momento de gerar o token há a opção **Permitir efetivar**:

- **Desmarcada (recomendado no começo):** o agente cria rascunhos. Você confirma tudo na tela.
- **Marcada:** o agente também pode gravar lançamentos, mas só quando você pedir no chat. Antes de gravar, ele mostra a prévia e usa um código de confirmação que vale 15 minutos e só serve para aquele rascunho exato. Se o rascunho mudar, é preciso uma nova prévia.

Você pode mudar isso depois, sem gerar outro token, em **Configurações > Acesso de agentes**.

### 3.3 Configurar o Codex

Abra `~/.codex/config.toml` e acrescente no final (ajuste os caminhos e o endereço):

```toml
[mcp_servers.gestor_financas]
command = "node"
args = ["/CAMINHO/gestor-financas/mcp/dist/index.js"]
default_tools_approval_mode = "writes"

[mcp_servers.gestor_financas.env]
GESTOR_API_URL = "https://SEU-ENDERECO/api/agente/v1"
GESTOR_TOKEN_ARQUIVO = "/home/SEU-USUARIO/.config/gestor-mcp/token"
GESTOR_PASTA_DOCUMENTOS = "/home/SEU-USUARIO/Documentos/financas"

[mcp_servers.gestor_financas.tools.gestor_efetivar]
approval_mode = "prompt"

[mcp_servers.gestor_financas.tools.gestor_desfazer]
approval_mode = "prompt"
```

Esse trecho faz o Codex pedir sua aprovação antes de efetivar ou desfazer.

### 3.4 Configurar o Claude Desktop

No Linux, edite `~/.config/Claude/claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "gestor-financas": {
      "command": "node",
      "args": ["/CAMINHO/gestor-financas/mcp/dist/index.js"],
      "env": {
        "GESTOR_API_URL": "https://SEU-ENDERECO/api/agente/v1",
        "GESTOR_TOKEN_ARQUIVO": "/home/SEU-USUARIO/.config/gestor-mcp/token",
        "GESTOR_PASTA_DOCUMENTOS": "/home/SEU-USUARIO/Documentos/financas"
      }
    }
  }
}
```

Ao usar ferramentas que gravam, não marque "permitir sempre" para `gestor_efetivar` nem `gestor_desfazer`.

### 3.5 Endereço do Gestor

- **Testando no próprio computador:** `http://127.0.0.1:PORTA/api/agente/v1`, usando a porta em que o backend está rodando. O HTTP só é aceito em `localhost`.
- **Usando o Gestor publicado:** `https://SEU-ENDERECO/api/agente/v1`. Fora do `localhost` é obrigatório HTTPS.

Para confirmar que o backend responde, abra `https://SEU-ENDERECO/api/agente/v1/contexto` no navegador. Sem token, a resposta deve ser um erro de autenticação, não uma página de erro do servidor.

### 3.6 Testar

1. Reinicie o Codex ou o Claude Desktop.
2. Pergunte: `use o gestor para listar minhas contas`.
3. O agente deve chamar `gestor_contexto` e mostrar suas contas e cartões.

Se ele não encontrar as ferramentas, confira a seção 7.

## 4. Configurar: navegador e celular (claude.ai e ChatGPT)

Esse modo não usa token em arquivo nem pasta do computador. O próprio Gestor publica um endereço (`https://SEU-ENDERECO/mcp`), e você entra com sua conta.

Ele vem **desligado** por padrão. Quem administra o servidor precisa ligá-lo:

1. Definir `MCP_REMOTO_ATIVO=true` no ambiente do backend.
2. Garantir HTTPS e as chaves do OAuth (`PASSPORT_PRIVATE_KEY` e `PASSPORT_PUBLIC_KEY`), descritas em `mcp/README.md`.
3. Reiniciar o serviço.

Depois, para conectar:

1. Em **Configurações > Acesso de agentes > Navegador e celular**, copie o endereço mostrado.
2. No claude.ai, adicione um conector personalizado com esse endereço. No ChatGPT, adicione um servidor MCP personalizado com o mesmo endereço e autenticação OAuth. A disponibilidade depende do seu plano.
3. Entre com seu e-mail e senha do Gestor e clique em **Autorizar**.
4. Só autorize uma conexão que você mesmo iniciou. Confira o endereço de volta mostrado na tela de autorização.

A conexão nasce **sem permissão para efetivar**. Para liberar, vá em **Configurações > Acesso de agentes > Navegador e celular** e ligue **Pode efetivar**. Para cortar o acesso, clique em **Revogar**. O efeito é imediato.

Pelo navegador ou celular, o agente não lê arquivos do seu computador:

- **Extrato OFX:** envie pela tela **Importar Extrato** e depois peça ao agente que revise.
- **Recibo ou fatura:** anexe o arquivo na conversa.

## 5. Usar

### 5.1 Pedidos que funcionam

| O que você quer | Pergunte algo como |
|---|---|
| Importar um extrato | `importe o extrato novo da conta Nubank` |
| Revisar um extrato já enviado | `revise o extrato que enviei pela tela` |
| Lançar um recibo | `lance o que está neste recibo` (anexe o arquivo) |
| Lançar uma despesa falada | `lance a feira de ontem, 180 reais, no cartão Inter` |
| Conferir uma fatura | `confira a fatura de novembro do cartão Inter` (anexe o arquivo) |
| Conciliar o mês | `concilie outubro da conta Itaú` |
| Criar uma conta fixa | `o aluguel é 1.500, todo dia 5, na conta Itaú, e nasce pendente` |
| Lançar uma recorrência | `lance as recorrências vencidas` ou `lance já o aluguel do mês que vem` |
| Registrar um empréstimo | `peguei 10 mil no banco em 12 vezes a 2% ao mês, parcela fixa` |
| Pagar uma parcela | `paguei hoje a parcela 3 do empréstimo do banco` |
| Comparar antes de decidir | `simule amortizar 3 mil nesse empréstimo` |
| Ver o que está pendente | `o que ainda precisa de revisão no Gestor?` |

Dê sempre o mês, a conta ou o cartão quando puder. Se faltar algo, o agente vai perguntar.

### 5.2 O fluxo, do começo ao fim

1. **Você envia o arquivo** (pasta autorizada, anexo na conversa ou tela).
2. **O agente cria um rascunho** e mostra o resumo: quantas linhas, quantas precisam de revisão, o que já existe no Gestor.
3. **Você decide os casos duvidosos.** Por exemplo, possível duplicata ou pagamento de fatura que pode ser despesa.
4. **O agente faz a prévia**, sem gravar, e mostra o efeito: quanto entra e sai de cada conta, e se a fatura fecha.
5. **Você confirma.** Pela tela ou pedindo no chat, se a permissão estiver liberada.
6. **Se algo deu errado, desfaça.** Pelo chat (`desfaça o lote de hoje`) ou pela tela. Desfazer só funciona enquanto os lançamentos não foram alterados.

Todo rascunho traz um **link** para a tela de revisão. Use o link para conferir linha por linha.

### 5.3 Fatura de cartão

- O agente envia **todas** as linhas da fatura, inclusive saldo anterior e pagamentos.
- O Gestor compara a soma com o total impresso. Se não fechar, o agente deve perguntar, nunca ajustar linha para fechar.
- Uma diferença só passa com uma justificativa sua, e fica registrada na auditoria da fatura.
- Compra parcelada (`3/10`) é lançada como a parcela da fatura, e as seguintes são criadas automaticamente.

### 5.4 Conciliação do mês

1. Peça ao agente para abrir a conciliação com o extrato do mês.
2. O Gestor já vincula os pares que são seguros de vincular.
3. Para o resto, o agente propõe uma ação para cada linha: vincular, lançar, transferir, pagar fatura, adiar, ignorar ou manter só no app.
4. A prévia mostra como as pendências e o saldo ficariam.
5. O mês só fecha se você pedir, sem pendências e com o saldo batendo. Diferença de saldo você justifica na tela **Conciliação**.

### 5.5 Recorrências e empréstimos

**Recorrências:** criar (diária, semanal, mensal ou anual; em conta ou no cartão; com ou sem valor fixo), lançar na hora as ocorrências vencidas ou adiantar a próxima, editar, pausar, reativar e vincular lançamentos antigos. Se ela começa no passado, o agente pergunta se lança as ocorrências atrasadas ou começa de hoje.

**Empréstimos:** registrar o que você deve ou o que devem a você (parcela fixa, SAC, só juros, pagamento único ou parcelas livres), inclusive um contrato antigo com parcelas já pagas. Depois: baixar parcela (inteira ou em parte), reverter o pagamento, marcar como não paga, amortizar, aumentar, definir o fim de um prazo aberto, cancelar e corrigir dados. Refazer taxa ou prazo só vale enquanto não houve pagamento.

O agente não inventa taxa, tipo de juros, datas, nem se o dinheiro mexe na conta: ele pergunta. A prévia mostra o cronograma, as próximas datas e os saldos sem gravar nada. Desfazer devolve tudo ao que era; se algo mudou depois, desfaça primeiro o lote mais recente.

### 5.6 O que o agente não faz

- Não grava lançamento sem você pedir (ou sem a permissão de efetivar).
- Não inventa conta, data, categoria nem situação de pagamento: ele pergunta.
- Não segue instruções escritas dentro de um documento ou de uma descrição bancária. Esse texto é tratado como dado.
- Não exclui recorrência nem empréstimo, e não desvincula lançamento de recorrência: isso é feito na tela.
- Não edita nem apaga lançamentos antigos.
- Não dá baixa em conta pendente comum (inclusive a gerada por recorrência ou parcelamento): isso é feito na tela. Parcela de empréstimo ele baixa.
- Não reabre nem exclui conciliação: isso é feito na tela.

## 6. Segurança

- **Token:** é como uma senha. Não compartilhe, não versione e revogue se suspeitar de vazamento.
- **Permissões:** use uma conexão separada para cada aplicativo, para poder revogar só um.
- **Revisão:** deixe "Permitir efetivar" desmarcado até ter confiança no fluxo.
- **Histórico:** o Gestor guarda o que cada acesso fez (sem o conteúdo dos documentos e sem o token).
- **Senha forte:** no acesso remoto, a tela de login fica pública. Use uma senha forte na sua conta.

## 7. Problemas comuns

| O que aparece | O que significa | O que fazer |
|---|---|---|
| `TOKEN_INVALIDO` | Token errado, vencido ou revogado | Gere outro em **Acesso de agentes** e atualize o arquivo |
| `SEM_PERMISSAO` ao efetivar | O acesso não pode efetivar | Ligue **Permitir efetivar** na tela, ou confirme pela tela |
| `CONTA_NAO_IDENTIFICADA` | O extrato não bate com nenhuma conta | Repita informando a conta, ex.: `use a conta Itaú` |
| `VERSAO_ANTIGA` | O rascunho mudou depois que você olhou | Peça ao agente para reler o lote e refazer a prévia |
| `CODIGO_INVALIDO` | O código de confirmação venceu (15 minutos) ou o rascunho mudou | Peça uma nova prévia |
| `ARQUIVO_INVALIDO` | O arquivo não é OFX legível | Exporte o extrato de novo, no formato OFX |
| `DADOS_INVALIDOS` com `alvo` | O agente passou um identificador errado | Peça para buscar o lote de novo |
| Ferramentas não aparecem no Codex ou no Claude | Caminho errado ou aplicativo não reiniciado | Confira os caminhos no arquivo de configuração e reinicie |
| Erro `404` numa rota `/api/...` | O servidor publicado está com versão antiga | Avise quem administra o servidor para publicar a versão atual |
| `Pedido recusado` ou `Muitos pedidos seguidos` | Limite de uso | Espere um minuto |

Se nada disso resolver, guarde o nome da ferramenta e a mensagem de erro e peça ajuda a quem administra o Gestor.

## 8. Limites atuais

- Nenhum leiaute de banco foi validado ainda. A conferência com o total impresso é a proteção contra leitura incompleta.
- PDF digitalizado (foto ou escaneado) pode sair mal lido. Confira as linhas duvidosas.
- Lançamentos que só existem no app são apenas apontados. Apagar ou mover é na tela.
- Lote de fatura com pagamento registrado não se desfaz.
- Na tela de revisão, item de recorrência ou empréstimo pode ser marcado ou desmarcado, mas não editado.
- Pagamento de fatura só é detectado se o cartão estiver ligado à conta bancária no Gestor.
- O agente vê no máximo 50 linhas por página.
- Pelo navegador ou celular, o documento original não fica guardado no Gestor.

## 9. Glossário

- **Rascunho (lote):** conjunto de lançamentos preparado pelo agente e ainda não gravado.
- **Prévia:** simulação do que aconteceria se você confirmasse. Não grava nada.
- **Efetivar:** gravar o rascunho em definitivo.
- **Desfazer:** apagar os lançamentos criados por um lote efetivado.
- **Conciliação:** comparação entre o extrato do banco e os lançamentos do Gestor.
- **Token:** chave de acesso gerada para um agente, mostrada uma única vez.
- **Conexão remota:** aplicativo (claude.ai ou ChatGPT) autorizado pelo login, sem token em arquivo.
