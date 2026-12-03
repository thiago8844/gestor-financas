<?php

namespace Tests\Feature;

use App\Models\AuditoriaFatura;
use App\Models\Cartao;
use App\Models\Categoria;
use App\Models\Conta;
use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Support\Agente\Habilidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgenteFaturaTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/agente/v1';

    private Conta $conta;
    private Cartao $cartao;
    private Categoria $categoria;
    private int $linha = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-25 12:00:00');
        $this->conta = Conta::factory()->create();
        $this->cartao = Cartao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id,
            'name' => 'Cartão', 'closing_day' => 30, 'due_day' => 10, 'active' => true,
        ]);
        $this->categoria = Categoria::create(['user_id' => $this->conta->user_id, 'name' => 'MERCADO']);
        $this->comoAgente();
    }

    private function comoAgente(): void
    {
        Sanctum::actingAs($this->conta->user, [Habilidades::LER, Habilidades::RASCUNHO, Habilidades::EFETIVAR]);
    }

    private function abrir(int $total, string $ref = 'fatura-nov', string $mes = '2026-11'): int
    {
        return $this->postJson(self::BASE . '/lotes', [
            'ref_cliente' => $ref, 'tipo' => 'FATURA', 'cartao_id' => $this->cartao->id,
            'mes_referencia' => $mes, 'total_informado_centavos' => $total,
        ])->assertSuccessful()->json('data.id');
    }

    private function linha(string $ref, int $centavos, string $acao = 'COMPRA', array $extra = []): array
    {
        $semCategoria = in_array($acao, ['SALDO_ANTERIOR', 'PAGAMENTO', 'PREENCHER_VALOR'], true);

        return [
            'ref' => $ref, 'acao' => $acao, 'descricao' => "Linha {$ref}", 'valor_centavos' => $centavos, 'data' => '2026-10-10',
            'origem' => ['linha' => ++$this->linha], ...($semCategoria ? [] : ['category_id' => $this->categoria->id]), ...$extra,
        ];
    }

    private function salvar(int $id, array $itens, array $extra = [])
    {
        return $this->putJson(self::BASE . "/lotes/{$id}/itens", [
            'versao' => LoteAgente::find($id)->versao, 'itens' => $itens, ...$extra,
        ]);
    }

    private function previa(int $id): array
    {
        return $this->postJson(self::BASE . "/lotes/{$id}/previa")->assertOk()->json();
    }

    private function efetivar(int $id, ?array $previa = null)
    {
        $previa ??= $this->previa($id);

        return $this->postJson(self::BASE . "/lotes/{$id}/efetivar", [
            'versao' => $previa['versao'], 'codigo_confirmacao' => $previa['codigo_confirmacao'] ?? 'nenhum',
        ]);
    }

    private function fatura(string $mes = '2026-11'): Fatura
    {
        return Fatura::whereDate('reference_month', "{$mes}-01")->firstOrFail();
    }

    private function noApp(float $valor, array $extra = []): Transacao
    {
        $fatura = Fatura::firstOrCreate(
            ['card_id' => $this->cartao->id, 'reference_month' => '2026-11-01 00:00:00'],
            ['user_id' => $this->conta->user_id, 'closing_date' => '2026-10-30', 'due_date' => '2026-11-10'],
        );

        return Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'card_id' => $this->cartao->id,
            'invoice_id' => $fatura->id, 'type' => 'EXPENSE', 'amount' => $valor, 'status' => 'PENDING',
            'accrual_date' => '2026-10-10', 'due_date' => '2026-11-10', 'description' => 'Já lançada', ...$extra,
        ]);
    }

    private function item(string $ref): ItemLoteAgente
    {
        return ItemLoteAgente::where('ref', $ref)->firstOrFail();
    }

    #[Test]
    public function compra_mais_iof_fecham_o_total_e_a_auditoria_confere(): void
    {
        $id = $this->abrir(10250);
        $this->salvar($id, [$this->linha('c', 10000), $this->linha('i', 250, 'IOF')])->assertOk();

        $previa = $this->previa($id);
        $this->assertSame(0, $previa['fatura']['diferenca_centavos']);
        $this->assertSame(0, $previa['conferencia_documento']['diferenca_centavos']);
        $this->assertDatabaseCount('invoices', 0);

        $this->efetivar($id, $previa)->assertOk()->assertJson(['lancamentos' => 2, 'auditoria' => ['diferenca_centavos' => 0]]);
        $this->efetivar($id, $previa)->assertOk();

        $this->assertSame(102.5, $this->fatura()->resumoValores()['total']);
        $this->assertSame(1, AuditoriaFatura::count());
    }

    #[Test]
    public function total_que_nao_fecha_exige_justificativa_e_registra_a_diferenca(): void
    {
        $id = $this->abrir(10250);
        $this->salvar($id, [$this->linha('c', 10000)])->assertOk();

        $previa = $this->previa($id);
        $this->assertSame(250, $previa['fatura']['diferenca_centavos']);
        $this->assertNull($previa['codigo_confirmacao']);
        $this->efetivar($id, $previa)->assertStatus(409);
        $this->assertDatabaseCount('transactions', 0);

        $this->salvar($id, [], ['justificativa' => 'IOF ficou de fora a pedido'])->assertOk();
        $this->efetivar($id)->assertOk()->assertJson(['auditoria' => ['diferenca_centavos' => 250]]);
        $this->assertSame('IOF ficou de fora a pedido', AuditoriaFatura::first()->note);
    }

    #[Test]
    public function linha_ja_lancada_nao_duplica_o_pareamento_e_um_para_um_e_sobra_aparece(): void
    {
        $this->noApp(50);
        $this->noApp(33, ['description' => 'Só no app', 'accrual_date' => '2026-10-02']);

        $id = $this->abrir(10000);
        $this->salvar($id, [$this->linha('a', 5000), $this->linha('b', 5000)])->assertOk()->assertJson(['refs_para_revisar' => []]);

        $this->assertSame('JA_NA_FATURA', $this->item('a')->motivo_revisao);
        $this->assertFalse($this->item('a')->selecionada);
        $this->assertNull($this->item('b')->motivo_revisao);
        $this->assertTrue($this->item('b')->selecionada);

        $previa = $this->previa($id);
        $this->assertSame(['Só no app'], array_column($previa['so_no_app'], 'descricao'));
        $this->assertSame(13300 - 10000, -$previa['fatura']['diferenca_centavos']);
    }

    #[Test]
    public function fatura_toda_lancada_so_registra_a_auditoria(): void
    {
        $this->noApp(50);
        $id = $this->abrir(5000);
        $this->salvar($id, [$this->linha('a', 5000)])->assertOk();

        $this->efetivar($id)->assertOk()->assertJson(['lancamentos' => 0, 'auditoria' => ['diferenca_centavos' => 0]]);
        $this->assertDatabaseCount('transactions', 1);
    }

    #[Test]
    public function saldo_anterior_e_pagamento_so_conferem_o_documento(): void
    {
        $id = $this->abrir(3000);
        $this->salvar($id, [
            $this->linha('s', 90000, 'SALDO_ANTERIOR'), $this->linha('p', 90000, 'PAGAMENTO'),
            $this->linha('c', 5000), $this->linha('e', 2000, 'ESTORNO'),
        ])->assertOk();
        $this->salvar($id, [['ref' => 'p', 'decisao' => 'IMPORTAR']])->assertStatus(422)->assertJson(['codigo' => 'SO_CONFERENCIA']);

        $this->efetivar($id)->assertOk()->assertJson(['lancamentos' => 2, 'auditoria' => ['diferenca_centavos' => 0]]);
        $this->assertSame(30.0, $this->fatura()->resumoValores()['total']);
    }

    #[Test]
    public function parcela_3_de_10_cria_de_3_a_10_a_partir_desta_fatura(): void
    {
        $id = $this->abrir(1096);
        $this->salvar($id, [$this->linha('p', 1096, 'PARCELA', ['parcela_atual' => 3, 'parcelas_total' => 10, 'data' => '2026-08-20'])])
            ->assertOk();

        $previa = $this->previa($id);
        $this->assertCount(7, $previa['parcelas_futuras']);
        $this->assertSame('2026-12', $previa['parcelas_futuras'][0]['fatura']);

        $this->efetivar($id, $previa)->assertOk()->assertJson(['lancamentos' => 8]);

        $parcelas = Transacao::with('fatura')->orderBy('installment_number')->get();
        $this->assertSame(range(3, 10), $parcelas->pluck('installment_number')->all());
        $this->assertSame(1, $parcelas->pluck('installment_group')->unique()->count());
        $this->assertSame('2026-11', $parcelas->first()->fatura->reference_month->format('Y-m'));
        $this->assertSame('2027-06', $parcelas->last()->fatura->reference_month->format('Y-m'));
        $this->assertDatabaseCount('invoices', 8);

        // A tela de grupo de parcelas lida com a série que começa no meio.
        Sanctum::actingAs($this->conta->user, ['*']);
        $this->getJson('/api/transacoes/grupos/' . $parcelas->first()->installment_group)
            ->assertOk()->assertJsonPath('data.pendentes', 8);

        // Na fatura seguinte, a 4/10 já está lançada.
        $this->comoAgente();
        $seguinte = $this->abrir(1096, 'fatura-dez', '2026-12');
        $this->salvar($seguinte, [$this->linha('q', 1096, 'PARCELA', ['parcela_atual' => 4, 'parcelas_total' => 10, 'data' => '2026-08-20'])])
            ->assertOk();
        $this->assertSame('JA_NA_FATURA', $this->item('q')->motivo_revisao);
    }

    public static function parecidos(): array
    {
        return [
            'data distante' => [['accrual_date' => '2026-09-01'], 'COMPRA', [], 'POSSIVEL_DUPLICATA'],
            'parcela com outro valor' => [['amount' => 50.01, 'installment_number' => 2, 'installment_total' => 3], 'PARCELA', ['parcela_atual' => 2, 'parcelas_total' => 3], 'VALOR_DIFERENTE'],
        ];
    }

    #[Test]
    #[DataProvider('parecidos')]
    public function lancamento_parecido_pede_revisao(array $noApp, string $acao, array $extra, string $motivo): void
    {
        $this->noApp(50, $noApp);
        $id = $this->abrir(5000);
        $this->salvar($id, [$this->linha('a', 5000, $acao, $extra)])->assertOk()->assertJson(['refs_para_revisar' => ['a']]);

        $this->assertSame($motivo, $this->item('a')->motivo_revisao);
        $this->assertFalse($this->item('a')->selecionada);
    }

    #[Test]
    public function compra_registrada_em_outra_fatura_pede_revisao(): void
    {
        $outra = $this->noApp(50);
        $dezembro = Fatura::create([
            'user_id' => $this->conta->user_id, 'card_id' => $this->cartao->id, 'reference_month' => '2026-12-01',
            'closing_date' => '2026-11-30', 'due_date' => '2026-12-10',
        ]);
        $outra->update(['invoice_id' => $dezembro->id]);

        $id = $this->abrir(5000);
        $this->salvar($id, [$this->linha('a', 5000)])->assertOk();

        $this->assertSame('OUTRA_FATURA', $this->item('a')->motivo_revisao);
    }

    #[Test]
    public function recorrencia_sem_valor_e_preenchida_e_desfazer_a_esvazia(): void
    {
        $vazio = $this->noApp(0, ['amount' => null, 'description' => 'Energia elétrica']);
        $id = $this->abrir(12000);
        $this->salvar($id, [$this->linha('a', 12000, 'COMPRA', ['descricao' => 'ENERGIA ELETRICA SA'])])->assertOk();
        $this->assertSame('LANCAMENTO_SEM_VALOR', $this->item('a')->motivo_revisao);

        $this->salvar($id, [['ref' => 'a', 'acao' => 'PREENCHER_VALOR', 'lancamento_id' => $vazio->id]])
            ->assertOk()->assertJson(['refs_para_revisar' => []]);
        $this->efetivar($id)->assertOk()->assertJson(['lancamentos' => 0, 'preenchidos' => 1, 'auditoria' => ['diferenca_centavos' => 0]]);
        $this->assertSame(120.0, (float) $vazio->fresh()->amount);

        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertOk();
        $this->assertNull($vazio->fresh()->amount);
        $this->assertDatabaseCount('transactions', 1);
    }

    #[Test]
    public function preencher_valor_so_aceita_lancamento_vazio_desta_fatura(): void
    {
        $comValor = $this->noApp(10);
        $id = $this->abrir(1000);

        $this->salvar($id, [$this->linha('a', 1000, 'PREENCHER_VALOR', ['lancamento_id' => $comValor->id])])
            ->assertStatus(422)->assertJson(['codigo' => 'ITEM_INVALIDO']);
    }

    #[Test]
    public function em_fatura_paga_o_lancamento_nasce_pago_muda_o_saldo_e_nao_se_desfaz_pelo_lote(): void
    {
        $this->noApp(50, ['status' => 'PAID', 'date' => '2026-10-20']);
        $id = $this->abrir(5250);
        $this->salvar($id, [$this->linha('a', 5000), $this->linha('i', 250, 'IOF')])->assertOk();

        $previa = $this->previa($id);
        $this->assertTrue($previa['fatura']['paga']);
        $this->assertSame(-5250, $previa['contas'][0]['saldo_depois_centavos']);
        $this->assertNotEmpty($previa['avisos']);

        $this->efetivar($id, $previa)->assertOk();
        $this->assertSame('PAID', Transacao::where('amount', 2.5)->first()->status->value);
        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertStatus(409)->assertJson(['codigo' => 'LANCAMENTO_ALTERADO']);
    }

    #[Test]
    public function em_fatura_paga_em_parte_o_ajuste_vai_para_o_saldo_levado_e_nao_para_a_conta(): void
    {
        $this->noApp(100);
        Sanctum::actingAs($this->conta->user, ['*']);
        $this->postJson("/api/faturas/{$this->fatura()->id}/pagar", ['date' => '2026-10-20', 'amount' => 40])->assertOk();
        $this->comoAgente();
        $saldo = (float) $this->conta->fresh()->saldo;

        $id = $this->abrir(10250);
        $this->salvar($id, [$this->linha('a', 10000), $this->linha('i', 250, 'IOF')])->assertOk();

        $previa = $this->previa($id);
        $this->assertSame(0, $previa['fatura']['diferenca_centavos']);
        $this->assertSame([], $previa['contas']);
        $this->assertStringContainsString('paga em parte', $previa['avisos'][0]);

        $this->efetivar($id, $previa)->assertOk()->assertJson(['lancamentos' => 1]);
        $this->assertSame($saldo, (float) $this->conta->fresh()->saldo);
        $this->assertSame(62.5, $this->fatura('2026-12')->resumoValores()['total']);
    }

    #[Test]
    public function lancamento_feito_a_mao_depois_da_analise_reabre_a_duvida(): void
    {
        $id = $this->abrir(5000);
        $this->salvar($id, [$this->linha('a', 5000)])->assertOk();
        $previa = $this->previa($id);
        $this->noApp(50);

        $this->efetivar($id, $previa)->assertStatus(409)->assertJson(['codigo' => 'HA_ITENS_PARA_REVISAR']);
        $this->assertDatabaseCount('transactions', 1);
    }

    #[Test]
    public function linhas_iguais_em_posicoes_diferentes_sao_duas_compras(): void
    {
        $id = $this->abrir(10000);
        $this->salvar($id, [$this->linha('a', 5000, 'COMPRA', ['descricao' => 'UBER']), $this->linha('b', 5000, 'COMPRA', ['descricao' => 'UBER'])])
            ->assertOk()->assertJson(['refs_para_revisar' => []]);
    }

    #[Test]
    public function acoes_e_cabecalho_nao_se_misturam_entre_os_tipos_de_lote(): void
    {
        $fatura = $this->abrir(5000);
        $this->salvar($fatura, [['ref' => 'x', 'acao' => 'DESPESA', 'descricao' => 'x', 'valor_centavos' => 1, 'data' => '2026-10-10', 'conta_id' => $this->conta->id, 'pago' => true]])
            ->assertStatus(422);

        $avulso = $this->postJson(self::BASE . '/lotes', ['ref_cliente' => 'avulso'])->json('data.id');
        $this->salvar($avulso, [$this->linha('c', 100)])->assertStatus(422);
        $this->salvar($avulso, [], ['justificativa' => 'x'])->assertStatus(422);
        $this->postJson(self::BASE . '/lotes', ['ref_cliente' => 'sem-cartao', 'tipo' => 'FATURA'])
            ->assertJsonValidationErrors(['cartao_id', 'mes_referencia', 'total_informado_centavos']);
    }

    #[Test]
    public function cartao_alheio_nao_abre_lote(): void
    {
        $alheio = Cartao::create([
            'user_id' => Conta::factory()->create()->user_id, 'account_id' => $this->conta->id,
            'name' => 'Alheio', 'closing_day' => 1, 'due_day' => 10, 'active' => true,
        ]);

        $this->postJson(self::BASE . '/lotes', [
            'ref_cliente' => 'x', 'tipo' => 'FATURA', 'cartao_id' => $alheio->id,
            'mes_referencia' => '2026-11', 'total_informado_centavos' => 1,
        ])->assertJsonValidationErrors('cartao_id');
    }

    #[Test]
    public function tela_corrige_total_e_efetiva(): void
    {
        $id = $this->abrir(9999);
        $this->salvar($id, [$this->linha('c', 5000)])->assertOk();
        Sanctum::actingAs($this->conta->user, ['*']);

        $versao = LoteAgente::find($id)->versao;
        $this->patchJson("/api/lotes/{$id}", ['versao' => $versao, 'total_informado_centavos' => 5000])
            ->assertOk()->assertJsonPath('efeito.fatura.diferenca_centavos', 0);
        // A tela edita a linha reenviando o que ela já tem, inclusive o cartão do lote.
        $this->patchJson("/api/lotes/{$id}/itens/{$this->item('c')->id}", ['descricao' => 'Feira', 'category_id' => $this->categoria->id])
            ->assertOk()->assertJsonPath('itens.0.descricao', 'Feira');
        $this->postJson("/api/lotes/{$id}/efetivar", ['versao' => $versao + 2])->assertOk();
    }
}
