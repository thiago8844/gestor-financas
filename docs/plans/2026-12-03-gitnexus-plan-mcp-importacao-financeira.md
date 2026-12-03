# MCP para preencher e conferir as finanças

> Estudo de viabilidade · 3 de dezembro de 2026 · versão local `4a0051038ffe0f063469f9052fba05f46cf9162c`. Índice GitNexus 17 commits atrás, identidade do indexador anterior desconhecida e sem camada PDG. Índice usado para localização. Comportamento conferido no código atual. Evidência v2, 13 caminhos, digest `d5c6806bf275145887725f7e5eefebac3f84e8069f721ece91f03875aae8f3ca`.

## Objetivo (§1)

Abrir o Codex Desktop, entregar um OFX e uma fatura, e depois encontrar no Gestor o trabalho salvo, com cada exceção identificada e um link para continuar. **Viabilidade alta para OFX, auditoria de fatura e conciliação. Viável com piloto por banco para PDF e CSV.**

## O que existe (§2–3)

- [verified] O OFX já salva o arquivo e suas linhas por usuário, detecta reenvio por hash, desmarca a transação com o mesmo identificador bancário (FITID) na conta e aplica regras salvas. A tela permite editar e selecionar. A confirmação cria transações pagas e transforma os demais itens pendentes em ignorados. Ver `backend/app/Actions/Ofx/ImportarArquivoOfx.php:25`, `backend/app/Actions/Ofx/ConfirmarImportacaoOfx.php:29` e `web/src/pages/ImportacaoOfx/RevisarImportacaoOfx.tsx:212`.
- [verified] O cartão aceita despesa, crédito, categoria e data da compra. A auditoria guarda total do banco, total do app, diferença e observação. O ajuste de fatura paga pode afetar a baixa ou o saldo levado à próxima. Ver `backend/app/Http/Controllers/FaturaController.php:133` e `backend/app/Actions/Faturas/LancarNaFatura.php:38`.
- [verified] A conciliação já compara tipo, valor, datas e descrição. O fechamento reconfere os vínculos, verifica pendências e exige justificativa para diferença de saldo conhecida. O fluxo de pagamento pode criar um ajuste automaticamente se o débito for maior que o pendente. Ver `backend/app/Support/Conciliacao/Conciliador.php:36`, `backend/app/Actions/Conciliacao/FecharConciliacao.php:24` e `backend/app/Actions/Conciliacao/ResolverPagamentoFaturaConciliacao.php:98`.

## O que falta (§4–5)

[inferred] As rotas atuais cobrem a revisão OFX, cartões, categorias e conciliação. Falta uma interface MCP e um lote revisável de linhas de PDF/CSV com origem, cartão e competência. A consulta GitNexus indicou os módulos. O impacto das classes de confirmação OFX e lançamento na fatura ficou `UNKNOWN`; os chamadores identificados em código incluem a confirmação da tela, o lançamento na fatura e a resolução de seu pagamento na conciliação. Ver `backend/routes/api.php:67`.

## Como funcionaria (§6)

Codex Desktop → MCP autenticado por HTTPS no seu servidor → operações do Laravel → mesmas telas. O documento local entra por upload autenticado do arquivo escolhido, que devolve um identificador privado. O MCP recebe esse identificador. Para o piloto, o upload pode usar a própria tela ou um pequeno enviador local acionado pelo Desktop. O servidor lê o OFX original. Para fatura, o Codex pode enviar as linhas extraídas com referência à página ou linha do CSV. O backend valida os dados e calcula os totais em centavos.

| Na revisão | Ação proposta |
| --- | --- |
| Nova e categorizada | Salvar selecionada para importar. Usar categorias existentes e permitir criar categoria quando necessário. |
| Sem categoria ou leitura incerta | Sinalizar “Revisar” e manter o rascunho acessível. A marca de dúvida deve ser independente da seleção para importar. |
| Mesmo FITID na mesma conta | Exibir “Já cadastrada”, desmarcar e vincular ao registro existente. |
| Valor, descrição e data parecidos | Desmarcar como “Possível duplicata”, mostrar os candidatos e permitir trazer a linha de volta. Duas compras iguais podem ser legítimas. |
| Regra aprendida | Mostrar quais linhas a regra alcança. Salvar a regra com sua categoria e aplicar ao lote indicado. Guardar sugestões ambíguas para revisão. |

## Ordem de entrega (§7)

1. **Piloto OFX.** Conectar o Desktop com credencial pessoal revogável e escopos de consulta e rascunho. Listar contas e categorias, abrir ou retomar lote, salvar classificação, regras e suspeitas. Devolver contagens e link da revisão. Enquanto houver dúvidas, manter o lote aberto. Disponibilizar efetivação como operação distinta, com versão do rascunho e comando explícito.
2. **Faturas CSV e PDF.** Começar com um cartão e um layout conhecido. Mostrar a prévia por competência e confrontar com compras e parcelas existentes. Separar compra, parcela atual, estorno, juros, IOF, saldo anterior e pagamento. Totalizar as linhas aplicáveis ao ciclo e comparar com o total impresso. PDF digitalizado entra com OCR se necessário. Valores ilegíveis permanecem pendentes. Depois da revisão, lançar só o que falta e registrar o total original na auditoria.
3. **Conciliação e alertas.** Reutilizar o extrato salvo, cruzar com os lançamentos efetivos e vincular pagamento de cartão à fatura e transferência às respectivas pontas. Informar no chat e no app o que existe só no banco, só no app, os valores divergentes e eventuais saldos ausentes. Para diferença sem explicação documental, devolver as linhas e manter a conciliação aberta. Para um fechamento sem divergências, usar a operação normal do sistema.

## Verificação (§8)

- Reenviar o mesmo arquivo, repetir a chamada após perda de conexão ou revisar simultaneamente pela tela e pelo chat deve preservar as decisões e produzir uma única gravação por item. Usar identificador da operação, transação e verificação de versão no servidor.
- Dois PIX do mesmo valor no mesmo dia devem continuar distinguíveis. Uma edição manual deve sobreviver a nova análise. O token de um usuário deve acessar apenas os recursos dele, inclusive IDs informados para conta, cartão e categoria.
- Uma compra de R$ 100 e IOF de R$ 2,50 devem produzir fatura de R$ 102,50. O débito de R$ 102,50 no extrato quita ou vincula a fatura uma única vez. Uma diferença de R$ 2,50 sem linha de IOF gera alerta. Repetir com fatura parcialmente paga e parcela já existente. Comparar resultados com a operação pela tela.

## Contexto para implementação (§11)

<details><summary>Arquivos, cenários e versão analisada</summary>

```json
{
  "implementation_context": {
    "task_summary": "Codex Desktop prepara OFX e faturas no servidor, identifica exceções, concilia e registra auditorias.",
    "evidence_provenance": {
      "schema_version": 2,
      "head_commit": "4a0051038ffe0f063469f9052fba05f46cf9162c",
      "generated_plan_path": "docs/plans/2026-12-03-gitnexus-plan-mcp-importacao-financeira.md",
      "global_dirty_digest": {
        "algorithm": "sha256",
        "canonicalization": "gitnexus-evidence-provenance-v2 NUL-framed UTF-8 records",
        "value": "d5c6806bf275145887725f7e5eefebac3f84e8069f721ece91f03875aae8f3ca"
      },
      "cited_path_manifest": [
        {
          "path": "backend/app/Actions/Conciliacao/FecharConciliacao.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:e153e117843fa30966f287ca236f65a12db2d4343adc75978a65a21744c12cd5",
          "index_digest": "sha256:e153e117843fa30966f287ca236f65a12db2d4343adc75978a65a21744c12cd5",
          "worktree_digest": "sha256:e153e117843fa30966f287ca236f65a12db2d4343adc75978a65a21744c12cd5",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/app/Actions/Conciliacao/ResolverPagamentoFaturaConciliacao.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:b7db69ab06991e0bf00f87a37c05e827bfd2690c4d2355240cdf7136f4c8d01b",
          "index_digest": "sha256:b7db69ab06991e0bf00f87a37c05e827bfd2690c4d2355240cdf7136f4c8d01b",
          "worktree_digest": "sha256:b7db69ab06991e0bf00f87a37c05e827bfd2690c4d2355240cdf7136f4c8d01b",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/app/Actions/Faturas/LancarNaFatura.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:30d17dd61dfbe5ebd3395a3310e52a3b2a332bbc8253b054c53e010311a31d53",
          "index_digest": "sha256:30d17dd61dfbe5ebd3395a3310e52a3b2a332bbc8253b054c53e010311a31d53",
          "worktree_digest": "sha256:30d17dd61dfbe5ebd3395a3310e52a3b2a332bbc8253b054c53e010311a31d53",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/app/Actions/Ofx/ConfirmarImportacaoOfx.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:d0c0bd663adcd84f49b80f38e1f909d03629485217ec70baf203c15513c2ad0c",
          "index_digest": "sha256:d0c0bd663adcd84f49b80f38e1f909d03629485217ec70baf203c15513c2ad0c",
          "worktree_digest": "sha256:d0c0bd663adcd84f49b80f38e1f909d03629485217ec70baf203c15513c2ad0c",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/app/Actions/Ofx/ImportarArquivoOfx.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:da885cd342082d4215f92018fb72f85b4f05e47edb394737aa4ed78106741d75",
          "index_digest": "sha256:da885cd342082d4215f92018fb72f85b4f05e47edb394737aa4ed78106741d75",
          "worktree_digest": "sha256:da885cd342082d4215f92018fb72f85b4f05e47edb394737aa4ed78106741d75",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/app/Http/Controllers/FaturaController.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:3724b990ff4694ad9a67e321fda2099def05830da8452b7d2eb618fafd11b1af",
          "index_digest": "sha256:3724b990ff4694ad9a67e321fda2099def05830da8452b7d2eb618fafd11b1af",
          "worktree_digest": "sha256:3724b990ff4694ad9a67e321fda2099def05830da8452b7d2eb618fafd11b1af",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/app/Support/Conciliacao/Conciliador.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:986a4693668d392cea27ccdc9ee5956e5c79e7b0068e8d4d718ecfdcb6589532",
          "index_digest": "sha256:986a4693668d392cea27ccdc9ee5956e5c79e7b0068e8d4d718ecfdcb6589532",
          "worktree_digest": "sha256:986a4693668d392cea27ccdc9ee5956e5c79e7b0068e8d4d718ecfdcb6589532",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/composer.json",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:8db51c03c68dd8f23293d66790550ad96ac7c2e3a960424333dc308f8e9babfe",
          "index_digest": "sha256:8db51c03c68dd8f23293d66790550ad96ac7c2e3a960424333dc308f8e9babfe",
          "worktree_digest": "sha256:8db51c03c68dd8f23293d66790550ad96ac7c2e3a960424333dc308f8e9babfe",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/routes/api.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:6a348f76b05e20b096d60ad0db69dbc4a0fbb011bcefa65c51452abe09b55158",
          "index_digest": "sha256:6a348f76b05e20b096d60ad0db69dbc4a0fbb011bcefa65c51452abe09b55158",
          "worktree_digest": "sha256:6a348f76b05e20b096d60ad0db69dbc4a0fbb011bcefa65c51452abe09b55158",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/tests/Feature/ConciliacaoTest.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:6cc6a2d39474dcd6f5ea63c6a53fdd95630e57f65ad84bd52ca2d15edab7c7f1",
          "index_digest": "sha256:6cc6a2d39474dcd6f5ea63c6a53fdd95630e57f65ad84bd52ca2d15edab7c7f1",
          "worktree_digest": "sha256:6cc6a2d39474dcd6f5ea63c6a53fdd95630e57f65ad84bd52ca2d15edab7c7f1",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/tests/Feature/FaturaPagamentoTest.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:ff3faff9c5709f8fb4170d9ac0a998487c3b95c07b9a6937d60ea2de04a8ec85",
          "index_digest": "sha256:ff3faff9c5709f8fb4170d9ac0a998487c3b95c07b9a6937d60ea2de04a8ec85",
          "worktree_digest": "sha256:ff3faff9c5709f8fb4170d9ac0a998487c3b95c07b9a6937d60ea2de04a8ec85",
          "untracked_digest": "absent"
        },
        {
          "path": "backend/tests/Feature/ImportacaoOfxTest.php",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:a3b61f7febfcc55be9d95098478cab61406d2a58975a8be9d8b3bb7fbcf1836e",
          "index_digest": "sha256:a3b61f7febfcc55be9d95098478cab61406d2a58975a8be9d8b3bb7fbcf1836e",
          "worktree_digest": "sha256:a3b61f7febfcc55be9d95098478cab61406d2a58975a8be9d8b3bb7fbcf1836e",
          "untracked_digest": "absent"
        },
        {
          "path": "web/src/pages/ImportacaoOfx/RevisarImportacaoOfx.tsx",
          "object_kind": {
            "head": "regular",
            "index": "regular",
            "worktree": "regular",
            "untracked": "absent"
          },
          "state": "clean",
          "rename_from": null,
          "rename_to": null,
          "head_digest": "sha256:667c1ddddb52ecd5b8c7ebee899ef3be51463cde418153bf0311166552b18608",
          "index_digest": "sha256:667c1ddddb52ecd5b8c7ebee899ef3be51463cde418153bf0311166552b18608",
          "worktree_digest": "sha256:667c1ddddb52ecd5b8c7ebee899ef3be51463cde418153bf0311166552b18608",
          "untracked_digest": "absent"
        }
      ]
    },
    "files_to_modify": [
      {
        "file": "web/src/pages/ImportacaoOfx/RevisarImportacaoOfx.tsx",
        "symbols": [
          "RevisarImportacaoOfx"
        ],
        "intended_change": "Exibir motivos, correspondências e filtro de revisão."
      },
      {
        "file": "backend/routes/api.php",
        "symbols": [],
        "intended_change": "Integrar operações autenticadas de documentos e revisão."
      }
    ],
    "tests": [
      {
        "file": "backend/tests/Feature/ImportacaoOfxTest.php",
        "scenarios": [
          "Reenvio, suspeita reversível e pendência retomável."
        ]
      },
      {
        "file": "backend/tests/Feature/FaturaPagamentoTest.php",
        "scenarios": [
          "IOF documentado, estorno, parcela já lançada e auditoria."
        ]
      },
      {
        "file": "backend/tests/Feature/ConciliacaoTest.php",
        "scenarios": [
          "Pagamento da fatura no OFX sem nova despesa e diferença inexplicada em aberto."
        ]
      }
    ],
    "verification_commands": [
      "No backend com banco isolado de testes: composer test"
    ],
    "assumptions": [
      "Primeiro cliente é o Codex Desktop. Confirmar acesso HTTPS e versão implantada no piloto.",
      "Verificar um extrato e uma fatura anonimizados de cada formato escolhido."
    ],
    "open_questions": [
      "Quais bancos e layouts entram no piloto?",
      "Qual política de confirmação habilitar depois de validar o modo de revisão?"
    ],
    "avoid": [
      "Criar despesa para pagamento de fatura já contabilizada.",
      "Deduzir juros pela diferença de totais.",
      "Entregar credencial de banco de dados ou escrita genérica ao agente."
    ]
  }
}
```

</details>

## Premissas (§12)

[assumed] O primeiro cliente será o Desktop e o piloto salvará tudo para revisão antes de efetivar. Validar em homologação a conectividade, a versão implantada, o upload e um par de documentos anonimizados do primeiro banco. Usar armazenamento privado, limitar o acesso ao dono do documento e registrar operação, origem e resultados sem reproduzir o arquivo inteiro em logs. Tratar o texto do arquivo como dados. O uso pelo ChatGPT web depende de configuração própria do servidor e das permissões disponíveis na conta. [Conexão MCP no Desktop](https://developers.openai.com/codex/mcp/) · [MCP personalizado no ChatGPT](https://developers.openai.com/api/docs/guides/custom-mcp-server)

## Critério de aceite (§13)

Após encerrar a conversa, abrir o Gestor e recuperar o mesmo lote com categorias, regras, vínculos e dúvidas. Ao efetivar, os lançamentos coincidem com a revisão, a auditoria registra os totais e toda divergência tem origem consultável. O piloto passa quando repetir o processo conserva o resultado.
