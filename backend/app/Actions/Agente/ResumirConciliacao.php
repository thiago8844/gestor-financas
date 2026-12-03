<?php

namespace App\Actions\Agente;

use App\Actions\Conciliacao\MontarRevisaoConciliacao;
use App\Enums\OrigemItemConciliacao;
use App\Models\Conciliacao;
use App\Support\Agente\Dinheiro;

/** A revisão da conciliação no tamanho que cabe na conversa: só o que ainda pede decisão. */
class ResumirConciliacao
{
    private const POR_PAGINA = 50;
    private const CANDIDATOS = 3;

    public static function executar(Conciliacao $conciliacao, int $pagina = 1): array
    {
        $revisao = MontarRevisaoConciliacao::executar($conciliacao->fresh());
        $centavos = fn ($v) => $v === null ? null : Dinheiro::centavos($v);
        $entrada = fn (array $e) => [
            'chave' => $e['chave'], 'data' => $e['date'], 'tipo' => $e['type'], 'descricao' => $e['description'],
            'valor_centavos' => $centavos(abs($e['amount'])),
        ];
        $abertas = collect($revisao['itens'])
            ->filter(fn (array $i) => $i['source'] === OrigemItemConciliacao::EXTRATO && $i['status']->bloqueiaFechamento())
            ->values();

        return [
            'id' => $conciliacao->id,
            'conta_id' => $conciliacao->account_id,
            'conta' => $conciliacao->conta?->name,
            'mes' => $conciliacao->reference_month->format('Y-m'),
            'status' => $conciliacao->fresh()->status,
            'resumo' => collect($revisao['resumo'])->except(['entradas', 'saidas'])->all(),
            'saldo' => [
                'data' => $revisao['saldo']['data'],
                'banco_centavos' => $centavos($revisao['saldo']['banco']),
                'app_centavos' => $centavos($revisao['saldo']['app']),
                'diferenca_centavos' => $centavos($revisao['saldo']['diferenca']),
            ],
            'linhas_em_aberto' => $abertas->forPage($pagina, self::POR_PAGINA)->map(fn (array $i) => [
                'linha_id' => $i['id'],
                'data' => $i['transaction_date'],
                'tipo' => $i['type'],
                'valor_centavos' => $centavos($i['amount']),
                'descricao' => $i['description'],
                'status' => $i['status'],
                'nota' => $i['note'],
                'sugestao' => $i['sugestao'] ? [...$entrada($i['sugestao']['entrada']), 'confianca' => $i['sugestao']['confianca']] : null,
                'candidatos' => collect($i['candidatos'])->take(self::CANDIDATOS)
                    ->map(fn (array $c) => [...$entrada($c['entrada']), 'diferenca_centavos' => $centavos($c['diferenca'])])->all(),
            ])->values()->all(),
            'pagina_linhas' => $pagina,
            'paginas_linhas' => max(1, (int) ceil($abertas->count() / self::POR_PAGINA)),
            'so_no_app' => collect($revisao['so_no_app'])->take(self::POR_PAGINA)->map($entrada)->values()->all(),
            'faturas' => collect($revisao['faturas'])->map(fn (array $f) => [
                'fatura_id' => $f['id'],
                'cartao' => $f['cartao'],
                'mes' => substr($f['reference_month'], 0, 7),
                'vencimento' => $f['due_date'],
                'total_centavos' => $centavos($f['total']),
                'pendente_centavos' => $centavos($f['pendente']),
                'paga' => $f['paga'],
                'pagamentos' => array_map(fn (array $p) => [
                    'data' => $p['data'], 'valor_centavos' => $centavos($p['valor']), 'conciliado' => $p['conciliado'],
                ], $f['pagamentos']),
            ])->all(),
            'motivos_bloqueio' => $revisao['motivos_bloqueio'],
            'link_conciliacao' => rtrim((string) config('app.frontend_url'), '/') . "/conciliacao/{$conciliacao->id}",
        ];
    }
}
