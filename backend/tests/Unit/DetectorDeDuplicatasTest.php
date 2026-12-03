<?php

namespace Tests\Unit;

use App\Enums\TransactionType;
use App\Support\Duplicatas\DetectorDeDuplicatas;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DetectorDeDuplicatasTest extends TestCase
{
    private function linha(int $id, array $extra = []): array
    {
        return [
            'id' => $id, 'conta_id' => 1, 'tipo' => TransactionType::EXPENSE, 'valor' => 50.0,
            'data' => Carbon::parse('2026-10-10'), 'descricao' => 'PIX MERCADO', 'categoria_id' => 7,
            'correspondente_id' => null, ...$extra,
        ];
    }

    private function lancamento(int $id, array $extra = []): array
    {
        return [
            'id' => $id, 'conta_id' => 1, 'tipo' => TransactionType::EXPENSE, 'valor' => 50.0,
            'data' => Carbon::parse('2026-10-10'), 'descricao' => 'Mercado', 'pendente' => false, 'fitid' => null, ...$extra,
        ];
    }

    private function analisar(array $linhas, array $lancamentos = [], array $faturas = [], array $comCartao = []): array
    {
        return (new DetectorDeDuplicatas())->analisar($linhas, $lancamentos, $faturas, $comCartao);
    }

    #[Test]
    public function dois_pix_iguais_e_um_lancamento_existente_marcam_apenas_um(): void
    {
        $r = $this->analisar([$this->linha(1), $this->linha(2)], [$this->lancamento(10)]);

        $this->assertSame(['POSSIVEL_DUPLICATA', null], [$r[1]['motivo'], $r[2]['motivo']]);
    }

    #[Test]
    public function lancamento_com_fitid_proprio_nao_vira_candidato(): void
    {
        $r = $this->analisar([$this->linha(1)], [$this->lancamento(10, ['fitid' => 'abc'])]);

        $this->assertNull($r[1]['motivo']);
    }

    #[Test]
    public function conta_a_pagar_e_apontada_como_pendente(): void
    {
        $r = $this->analisar([$this->linha(1)], [$this->lancamento(10, ['pendente' => true])]);

        $this->assertSame('LANCAMENTO_PENDENTE', $r[1]['motivo']);
        $this->assertTrue($r[1]['desmarcar']);
    }

    #[Test]
    public function pagamento_de_fatura_e_reconhecido_pelo_valor_ou_pela_descricao_so_na_conta_do_cartao(): void
    {
        $faturas = [['conta_id' => 1, 'valor' => 102.5, 'data' => Carbon::parse('2026-10-12'), 'descricao' => 'Fatura X 10/2026']];

        $r = $this->analisar(
            [$this->linha(1, ['valor' => 102.5, 'descricao' => 'DEBITO AUTOMATICO']), $this->linha(2, ['descricao' => 'PAGAMENTO DE FATURA']),
                $this->linha(3, ['descricao' => 'PAGAMENTO DE FATURA', 'conta_id' => 2])],
            [], $faturas, [1]
        );

        $this->assertSame(['PAGAMENTO_DE_FATURA', 'PAGAMENTO_DE_FATURA', null], [$r[1]['motivo'], $r[2]['motivo'], $r[3]['motivo']]);
    }

    #[Test]
    public function valor_oposto_em_outra_conta_sugere_transferencia(): void
    {
        $r = $this->analisar([$this->linha(1)], [$this->lancamento(10, ['conta_id' => 2, 'tipo' => TransactionType::INCOME])]);

        $this->assertSame('TRANSFERENCIA_PROVAVEL', $r[1]['motivo']);
    }

    #[Test]
    public function mesmo_fitid_e_ja_cadastrada_e_falta_de_categoria_pede_revisao_sem_desmarcar(): void
    {
        $r = $this->analisar(
            [$this->linha(1, ['correspondente_id' => 10]), $this->linha(2, ['categoria_id' => null, 'valor' => 9.9])],
            [$this->lancamento(10, ['fitid' => 'abc'])]
        );

        $this->assertSame('JA_CADASTRADA', $r[1]['motivo']);
        $this->assertSame('SEM_CATEGORIA', $r[2]['motivo']);
        $this->assertTrue($r[2]['revisar']);
        $this->assertFalse($r[2]['desmarcar']);
    }
}
