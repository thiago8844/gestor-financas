<?php

namespace App\Http\Resources;

use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Support\Lotes\DescreverContrato;

/** O formato de lote e itens, o mesmo para a tela e para o agente. */
class LoteAgenteResource
{
    public static function resumo(LoteAgente $lote): array
    {
        $itens = $lote->itens()->get(['id', 'selecionada', 'revisar', 'valor_centavos']);

        return [
            'id' => $lote->id,
            'alvo' => "lote:{$lote->id}",
            'ref_cliente' => $lote->ref_cliente,
            'titulo' => $lote->titulo,
            'tipo' => $lote->tipo,
            'status' => $lote->status,
            'versao' => $lote->versao,
            ...($lote->ehFatura() ? [
                'cartao_id' => $lote->card_id,
                'cartao' => $lote->cartao?->name,
                'mes_referencia' => $lote->mes_referencia->format('Y-m'),
                'total_informado_centavos' => $lote->total_informado_centavos,
                'justificativa' => $lote->justificativa,
            ] : []),
            ...($lote->ehConciliacao() ? [
                'conciliacao_id' => $lote->reconciliation_id,
                'conta' => $lote->conciliacao?->conta?->name,
                'mes_referencia' => $lote->mes_referencia->format('Y-m'),
                'finalizar' => $lote->finalizar,
            ] : []),
            'documento' => $lote->documento ? ['id' => $lote->documento->id, 'nome' => $lote->documento->original_name] : null,
            'itens' => $itens->count(),
            'selecionados' => $itens->where('selecionada', true)->count(),
            'para_revisar' => $itens->where('revisar', true)->count(),
            'resultado' => $lote->resultado,
            'criado_em' => $lote->created_at->toIso8601String(),
            'link_revisao' => self::link($lote),
        ];
    }

    public static function item(ItemLoteAgente $item): array
    {
        return [
            'id' => $item->id,
            'ref' => $item->ref,
            ...$item->paraEntrada(),
            'conta' => $item->conta?->name,
            'conta_destino' => $item->contaDestino?->name,
            'cartao' => $item->cartao?->name,
            ...(isset($item->dados['fatura_id']) ? ['fatura' => self::fatura($item->dados['fatura_id'])] : []),
            'categoria' => $item->categoria?->name,
            ...(in_array($item->acao, ItemLoteAgente::ACOES_CONTRATOS, true) ? ['detalhes' => DescreverContrato::linhas($item)] : []),
            'selecionada' => $item->selecionada,
            'revisar' => $item->revisar,
            'motivo' => $item->motivo_revisao,
            'candidatos' => $item->candidatos ?? [],
            'editado_pelo_usuario' => $item->editado_pelo_usuario_at !== null,
        ];
    }

    private static function fatura(int $id): ?string
    {
        $fatura = Fatura::with('cartao:id,name')->find($id);

        return $fatura ? "{$fatura->cartao?->name} {$fatura->reference_month->format('m/Y')}" : null;
    }

    public static function link(LoteAgente $lote): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . "/lotes/{$lote->id}";
    }
}
