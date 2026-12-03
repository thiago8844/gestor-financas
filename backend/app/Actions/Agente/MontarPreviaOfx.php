<?php

namespace App\Actions\Agente;

use App\Enums\OfxImportItemStatus;
use App\Enums\OfxImportStatus;
use App\Enums\TransactionType;
use App\Models\Conta;
use App\Models\OfxImport;
use App\Support\Agente\CodigoConfirmacao;
use App\Support\Agente\Dinheiro;
use App\Support\Agente\ErroAgente;

class MontarPreviaOfx
{
    /** O que vai acontecer se efetivar agora. Não grava nada. */
    public static function executar(OfxImport $import, ?int $tokenId): array
    {
        if ($import->status !== OfxImportStatus::STAGED) {
            throw new ErroAgente('LOTE_FINALIZADO', 'Esta importação já foi confirmada ou desfeita.', 409);
        }

        if ($import->analisada_at === null) {
            throw new ErroAgente('NAO_ANALISADA', 'Envie o arquivo OFX pelo agente para analisar este rascunho antes.', 409);
        }

        $itens = $import->itens()->get();
        $pendentes = $itens->where('status', OfxImportItemStatus::PENDENTE);
        $selecionados = $pendentes->where('selecionada', true);
        $revisar = $pendentes->where('revisar', true);

        $contas = $selecionados->groupBy('account_id')->map(function ($grupo, $contaId) {
            $conta = Conta::find($contaId);
            $entradas = Dinheiro::centavos($grupo->where('type', TransactionType::INCOME)->sum('amount'));
            $saidas = Dinheiro::centavos($grupo->where('type', TransactionType::EXPENSE)->sum('amount'));
            $saldo = Dinheiro::centavos($conta->saldo);

            return [
                'conta_id' => $conta->id,
                'conta' => $conta->name,
                'entradas_centavos' => $entradas,
                'saidas_centavos' => $saidas,
                'saldo_atual_centavos' => $saldo,
                'saldo_depois_centavos' => $saldo + $entradas - $saidas,
            ];
        })->values()->all();

        $bloqueios = [];

        if ($revisar->isNotEmpty()) {
            $bloqueios[] = "Há {$revisar->count()} linha(s) para revisar. Decida importar ou ignorar cada uma.";
        }

        if ($selecionados->isEmpty()) {
            $bloqueios[] = 'Nenhuma linha selecionada para importar.';
        }

        $avisos = [];
        $fora = $pendentes->count() - $selecionados->count();

        if ($fora > 0) {
            $avisos[] = "{$fora} linha(s) não selecionada(s) serão marcadas como ignoradas.";
        }

        return [
            'alvo' => "ofx:{$import->id}",
            'versao' => $import->versao,
            'contagens' => [
                'importar' => $selecionados->count(),
                'ignorar' => $fora,
                'duplicadas' => $itens->where('status', OfxImportItemStatus::DUPLICADA)->count(),
                'revisar' => $revisar->count(),
            ],
            'contas' => $contas,
            'bloqueios' => $bloqueios,
            'avisos' => $avisos,
            'codigo_confirmacao' => $bloqueios ? null : CodigoConfirmacao::emitir(
                $import->user_id, $tokenId, "ofx:{$import->id}", $import->versao, $selecionados->pluck('id')->all()
            ),
        ];
    }
}
