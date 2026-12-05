<?php

namespace App\Actions\Lotes;

use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Agente\ErroAgente;
use App\Support\Duplicatas\MotivoRevisao;
use App\Support\Lotes\RegrasItemLote;

class SalvarItensLote
{
    public const IMPORTAR = 'IMPORTAR';
    public const IGNORAR = 'IGNORAR';

    /**
     * Cria itens novos (por `ref`) e edita os existentes. Repetir o mesmo pedido não muda nada e é
     * aceito mesmo com versão antiga.
     *
     * Em item novo ou com mudança financeira, a análise é refeita e uma dúvida nova fica aberta:
     * `decisao: IMPORTAR` só resolve a dúvida de quem já a viu.
     *
     * @param array<int, array<string, mixed>> $edicoes
     * @param int|null $versao obrigatória para o agente; a tela edita uma linha por vez e não envia
     * @param array{total_informado_centavos?: int, justificativa?: ?string, finalizar?: bool} $cabecalho
     *        total e justificativa em lote de fatura; finalizar em lote de conciliação
     * @return int quantos itens foram criados ou mudaram
     */
    public static function executar(LoteAgente $lote, ?int $versao, array $edicoes, bool $peloUsuario = false, array $cabecalho = []): int
    {
        return $lote->comBloqueio(function (LoteAgente $lote) use ($versao, $edicoes, $peloUsuario, $cabecalho) {
            $lote->exigirRascunho();

            $aceitos = match (true) {
                $lote->ehFatura() => ['total_informado_centavos', 'justificativa'],
                $lote->ehConciliacao() => ['finalizar'],
                default => [],
            };

            if (array_diff(array_keys($cabecalho), $aceitos)) {
                throw new ErroAgente('ITEM_INVALIDO', 'Total e justificativa só existem em lote de fatura; finalizar, em lote de conciliação.');
            }

            $lote->fill($cabecalho);
            $mudouCabecalho = $lote->isDirty();

            $existentes = $lote->itens()->get()->keyBy('ref');
            $mudados = [];
            $editadosPeloUsuario = [];

            foreach ($edicoes as $edicao) {
                $ref = (string) $edicao['ref'];
                $item = $existentes->get($ref) ?? new ItemLoteAgente(['batch_id' => $lote->id, 'ref' => $ref]);
                $campos = array_intersect_key($edicao, array_flip(RegrasItemLote::CAMPOS));
                $reanalisar = !$item->exists;

                if (!$item->exists || $campos) {
                    $base = [];

                    if ($item->exists) {
                        $base = $item->paraEntrada();

                        // Trocar a ação descarta o que só valia para a anterior.
                        if (isset($campos['acao']) && $campos['acao'] !== $item->acao) {
                            $mantidos = ['descricao', 'valor_centavos', 'data', 'origem', 'leitura_incerta'];

                            // Reclassificar a linha da fatura não perde a categoria já escolhida.
                            if ($lote->ehFatura() && in_array($campos['acao'], ItemLoteAgente::LANCAVEIS_FATURA, true)) {
                                $mantidos[] = 'category_id';
                            }

                            if ($lote->ehConciliacao()) {
                                array_push($mantidos, 'linha_id', 'chave', 'category_id');
                            }

                            // Cada ação de contrato tem campos próprios: só o alvo sobrevive à troca.
                            if ($lote->ehContratos()) {
                                $mantidos = ['data', 'origem', 'leitura_incerta', 'recorrencia_id', 'emprestimo_id'];
                            }

                            $base = array_intersect_key($base, array_flip($mantidos));

                            // Cada ação de conciliação aceita um conjunto: o que não serve à nova sai.
                            if ($lote->ehConciliacao()) {
                                $nova = $campos['acao'];

                                if (!in_array($nova, [ItemLoteAgente::VINCULAR, ...ItemLoteAgente::ACOES_SO_NO_APP], true)) {
                                    unset($base['chave']);
                                }

                                if (!in_array($nova, [ItemLoteAgente::LANCAR, ItemLoteAgente::PAGAR_FATURA], true)) {
                                    unset($base['category_id']);
                                }

                                if (in_array($nova, ItemLoteAgente::ACOES_SO_NO_APP, true)) {
                                    unset($base['linha_id']);
                                }
                            }
                        }

                        // Trocou a linha ou o lançamento: a descrição copiada do anterior não vale.
                        if ($lote->ehConciliacao() && (self::mudou($base, $campos, 'linha_id') || self::mudou($base, $campos, 'chave'))) {
                            unset($base['descricao']);
                        }
                    }

                    if ($lote->ehContratos()) {
                        // Trocou a parcela ou o empréstimo: o restante copiado da anterior não vale.
                        if (($item->acao === ItemLoteAgente::BAIXAR_PARCELA)
                            && (self::mudou($base, $campos, 'parcela') || self::mudou($base, $campos, 'emprestimo_id'))) {
                            unset($base['valor_centavos']);
                        }
                    // Mudou o valor ou o número de parcelas: a divisão anterior não vale mais.
                    } elseif (self::mudou($base, $campos, 'parcelas')) {
                        unset($base['pago'], $base['parcelas_pagas'], $base['modo_centavos'], $base['valores_parcelas_centavos']);
                    } elseif (self::mudou($base, $campos, 'valor_centavos')) {
                        unset($base['valores_parcelas_centavos']);
                    }

                    $colunas = RegrasItemLote::colunas($lote, $ref, [...$base, ...$campos]);

                    // O MySQL reordena as chaves do JSON: mesmo conteúdo não é mudança.
                    foreach (['dados', 'origem'] as $json) {
                        if ($item->exists && $colunas[$json] == $item->{$json}) {
                            unset($colunas[$json]);
                        }
                    }

                    $item->fill($colunas);
                    $reanalisar = !$item->exists || $item->isDirty(RegrasItemLote::CAMPOS_FINANCEIROS);
                }

                $decisao = $edicao['decisao'] ?? null;

                if ($decisao === self::IMPORTAR && in_array($item->acao, ItemLoteAgente::SO_CONFERENCIA, true)) {
                    throw new ErroAgente('SO_CONFERENCIA', "O item {$ref} é saldo anterior ou pagamento: serve para conferir o total e não vira lançamento.");
                }

                if ($decisao !== null && !$reanalisar) {
                    $importar = $decisao === self::IMPORTAR;

                    if ($importar && !$peloUsuario && $item->motivo_revisao === MotivoRevisao::PAGAMENTO_DE_FATURA) {
                        throw new ErroAgente(
                            'PAGAMENTO_DE_FATURA',
                            "O item {$ref} parece pagamento de fatura e não vira despesa. Resolva pela conciliação, ou o usuário decide na tela."
                        );
                    }

                    $item->selecionada = $importar;
                    $item->revisar = false;
                }

                if ($item->exists && !$item->isDirty()) {
                    continue;
                }

                if ($item->editado_pelo_usuario_at && !$peloUsuario && empty($edicao['sobrescrever_edicao_usuario'])) {
                    $editadosPeloUsuario[] = $ref;
                    continue;
                }

                if ($peloUsuario) {
                    $item->editado_pelo_usuario_at = now();
                }

                $mudados[$ref] = [$item, $reanalisar, $decisao];
            }

            if ($editadosPeloUsuario) {
                throw new ErroAgente(
                    'EDITADO_PELO_USUARIO',
                    'Há itens que o usuário editou na tela. Só sobrescreva se ele pedir, com sobrescrever_edicao_usuario.',
                    409,
                    ['refs' => $editadosPeloUsuario]
                );
            }

            if (!$mudados && !$mudouCabecalho) {
                return 0;
            }

            if ($versao !== null) {
                $lote->exigirVersao($versao);
            }

            $novos = count(array_filter($mudados, fn ($m) => !$m[0]->exists));

            if ($existentes->count() + $novos > LoteAgente::MAXIMO_ITENS) {
                throw new ErroAgente('LOTE_CHEIO', 'Um lote aceita no máximo ' . LoteAgente::MAXIMO_ITENS . ' itens.');
            }

            foreach ($mudados as [$item]) {
                $item->save();
            }

            if ($mudados) {
                self::anotar($lote, $mudados);
            }

            $lote->versao++;
            $lote->save();

            return count($mudados);
        });
    }

    private static function mudou(array $base, array $campos, string $campo): bool
    {
        $padrao = $campo === 'parcelas' ? 1 : null;

        return $base && array_key_exists($campo, $campos) && ($campos[$campo] ?? $padrao) != ($base[$campo] ?? $padrao);
    }

    /** @param array<string, array{0: ItemLoteAgente, 1: bool, 2: ?string}> $mudados */
    private static function anotar(LoteAgente $lote, array $mudados): void
    {
        $achados = AnalisarLote::achados($lote);

        foreach ($mudados as [$item, $reanalisar, $decisao]) {
            if ($reanalisar) {
                $achado = $achados[$item->id];
                $item->fill([
                    'motivo_revisao' => $achado['motivo'],
                    'revisar' => $achado['revisar'],
                    'candidatos' => $achado['candidatos'] ?: null,
                    'selecionada' => $decisao === self::IGNORAR ? false : !$achado['desmarcar'],
                ]);

                // Quem manda ignorar já resolveu a dúvida.
                if ($decisao === self::IGNORAR) {
                    $item->revisar = false;
                }
            } elseif ($item->motivo_revisao === MotivoRevisao::SEM_CATEGORIA && $item->category_id !== null) {
                $item->fill(['motivo_revisao' => null, 'revisar' => false]);
            }

            $item->save();
        }
    }
}
