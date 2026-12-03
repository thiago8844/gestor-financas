<?php

namespace App\Support\Duplicatas;

use App\Enums\TransactionType;
use App\Support\Conciliacao\Conciliador;
use App\Support\Conciliacao\Dto\EntradaRazao;
use App\Support\Conciliacao\Dto\LinhaExtrato;
use Illuminate\Support\Str;

/**
 * Diz, para cada linha de um extrato, se ela parece já estar no app ou ser algo que não deve virar
 * lançamento. Classe pura (sem banco). O pareamento é 1:1: dois PIX iguais com um só lançamento
 * existente marcam apenas um.
 *
 * Linha:      id, conta_id, tipo (TransactionType), valor (float), data (Carbon), descricao,
 *             categoria_id (?int), correspondente_id (?int, mesmo FITID já na conta)
 * Lançamento: id, conta_id, tipo, valor, data, descricao, pendente (bool), fitid (?string)
 * Fatura:     conta_id (conta que paga), valor, data (vencimento ou baixa), descricao
 */
class DetectorDeDuplicatas
{
    private const DIAS_DUPLICATA = 4;
    private const DIAS_TRANSFERENCIA = 2;
    private const DIAS_FATURA = 25;

    /**
     * @param int[] $contasComCartao
     * @return array<int, array{motivo: ?string, revisar: bool, desmarcar: bool, candidatos: array}>
     */
    public function analisar(array $linhas, array $lancamentos, array $faturas, array $contasComCartao): array
    {
        $resultado = [];
        $usados = [];

        foreach ($linhas as $linha) {
            if ($linha['correspondente_id'] !== null) {
                $usados[$linha['correspondente_id']] = true;
                $correspondentes = array_filter($lancamentos, fn ($l) => $l['id'] === $linha['correspondente_id']);
                $resultado[$linha['id']] = $this->marcar(
                    MotivoRevisao::JA_CADASTRADA, false, true, array_map($this->candidato(...), array_values($correspondentes))
                );
            }
        }

        $faturasUsadas = [];

        foreach ($this->restantes($linhas, $resultado) as $linha) {
            if ($linha['tipo'] !== TransactionType::EXPENSE || !in_array($linha['conta_id'], $contasComCartao, true)) {
                continue;
            }

            $indice = $this->faturaCompativel($linha, $faturas, $faturasUsadas);

            if ($indice === null && !$this->pareceFatura($linha['descricao'])) {
                continue;
            }

            if ($indice !== null) {
                $faturasUsadas[$indice] = true;
            }

            $resultado[$linha['id']] = $this->marcar(MotivoRevisao::PAGAMENTO_DE_FATURA, true, true, $indice === null ? [] : [[
                'id' => null,
                'data' => $faturas[$indice]['data']->toDateString(),
                'valor_centavos' => (int) round($faturas[$indice]['valor'] * 100),
                'descricao' => $faturas[$indice]['descricao'],
            ]]);
        }

        // Primeiro o que já está pago (duplicata), depois o que está esperando pagamento.
        // Lançamento com FITID próprio é outra linha do banco, não esta.
        $this->parear(
            $linhas, $resultado, $usados, MotivoRevisao::POSSIVEL_DUPLICATA, self::DIAS_DUPLICATA,
            array_filter($lancamentos, fn ($l) => !$l['pendente'] && !$l['fitid']),
            fn ($linha, $l) => $l['conta_id'] === $linha['conta_id'], false
        );
        $this->parear(
            $linhas, $resultado, $usados, MotivoRevisao::LANCAMENTO_PENDENTE, self::DIAS_DUPLICATA,
            array_filter($lancamentos, fn ($l) => $l['pendente']),
            fn ($linha, $l) => $l['conta_id'] === $linha['conta_id'], false
        );
        $this->parear(
            $linhas, $resultado, $usados, MotivoRevisao::TRANSFERENCIA_PROVAVEL, self::DIAS_TRANSFERENCIA,
            array_filter($lancamentos, fn ($l) => !$l['pendente']),
            fn ($linha, $l) => $l['conta_id'] !== $linha['conta_id'], true
        );

        foreach ($this->restantes($linhas, $resultado) as $linha) {
            $resultado[$linha['id']] = $linha['categoria_id'] === null
                ? $this->marcar(MotivoRevisao::SEM_CATEGORIA, true, false)
                : $this->marcar(null, false, false);
        }

        return $resultado;
    }

    /** @param bool $inverter procura o tipo oposto (o outro lado de uma transferência) */
    private function parear(
        array $linhas, array &$resultado, array &$usados, string $motivo, int $dias,
        array $lancamentos, callable $contaServe, bool $inverter
    ): void {
        $conciliador = new Conciliador($dias);

        foreach ($this->restantes($linhas, $resultado) as $linha) {
            $tipo = $linha['tipo'];

            if ($inverter) {
                $tipo = $tipo === TransactionType::EXPENSE ? TransactionType::INCOME : TransactionType::EXPENSE;
            }

            $livres = array_filter($lancamentos, fn ($l) => !isset($usados[$l['id']]) && $contaServe($linha, $l));
            $pares = $conciliador->parear(
                [new LinhaExtrato($linha['id'], $tipo, $linha['valor'], $linha['data'], $linha['descricao'])],
                array_map(fn ($l) => new EntradaRazao(
                    (string) $l['id'], EntradaRazao::ORIGEM_TRANSACAO, $l['tipo'], $l['valor'], $l['data'], $l['descricao'], [$l['id']]
                ), array_values($livres))
            );

            if (!isset($pares[$linha['id']])) {
                continue;
            }

            $id = (int) $pares[$linha['id']]['chave'];
            $usados[$id] = true;
            $escolhido = array_values(array_filter($livres, fn ($l) => $l['id'] === $id))[0];
            $resultado[$linha['id']] = $this->marcar($motivo, true, true, [$this->candidato($escolhido)]);
        }
    }

    private function restantes(array $linhas, array $resultado): array
    {
        return array_filter($linhas, fn ($linha) => !isset($resultado[$linha['id']]));
    }

    private function faturaCompativel(array $linha, array $faturas, array $usadas): ?int
    {
        foreach ($faturas as $indice => $fatura) {
            if (
                !isset($usadas[$indice])
                && $fatura['conta_id'] === $linha['conta_id']
                && abs($fatura['valor'] - $linha['valor']) < 0.005
                && Conciliador::dias($fatura['data'], $linha['data']) <= self::DIAS_FATURA
            ) {
                return $indice;
            }
        }

        return null;
    }

    private function pareceFatura(string $descricao): bool
    {
        $texto = Str::upper(Str::ascii($descricao));

        return (bool) preg_match('/(PAG\w*\s+(DE\s+|DA\s+)?FATURA)|(FATURA.*CART)|(PAG\w*\s+(DE\s+|DO\s+)?CARTAO)/', $texto);
    }

    private function marcar(?string $motivo, bool $revisar, bool $desmarcar, array $candidatos = []): array
    {
        return compact('motivo', 'revisar', 'desmarcar', 'candidatos');
    }

    private function candidato(array $lancamento): array
    {
        return [
            'id' => $lancamento['id'],
            'data' => $lancamento['data']->toDateString(),
            'valor_centavos' => (int) round($lancamento['valor'] * 100),
            'descricao' => $lancamento['descricao'],
        ];
    }
}
