<?php

namespace Tests\Feature;

use App\Models\Cartao;
use App\Models\Categoria;
use App\Models\Conta;
use App\Models\Fatura;
use App\Models\ItemLoteAgente;
use App\Models\LoteAgente;
use App\Models\Transacao;
use App\Models\Transferencia;
use App\Support\Agente\Habilidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgenteLoteTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/agente/v1';

    private Conta $conta;
    private Conta $reserva;
    private Cartao $cartao;
    private Categoria $categoria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-10-20 12:00:00');
        $this->conta = Conta::factory()->create();
        $this->reserva = Conta::factory()->create(['user_id' => $this->conta->user_id]);
        $this->cartao = Cartao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->reserva->id,
            'name' => 'Cartão', 'closing_day' => 10, 'due_day' => 20, 'active' => true,
        ]);
        $this->categoria = Categoria::create(['user_id' => $this->conta->user_id, 'name' => 'MERCADO']);
        $this->comoAgente();
    }

    private function comoAgente(array $habilidades = [Habilidades::LER, Habilidades::RASCUNHO, Habilidades::EFETIVAR]): void
    {
        Sanctum::actingAs($this->conta->user, $habilidades);
    }

    private function comoTela(): void
    {
        Sanctum::actingAs($this->conta->user, ['*']);
    }

    private function abrir(string $ref = 'lote-1'): int
    {
        return $this->postJson(self::BASE . '/lotes', ['ref_cliente' => $ref])->assertSuccessful()->json('data.id');
    }

    private function despesa(string $ref = 'a', array $extra = []): array
    {
        return [
            'ref' => $ref, 'acao' => 'DESPESA', 'descricao' => 'Feira', 'valor_centavos' => 5000, 'data' => '2026-10-05',
            'conta_id' => $this->conta->id, 'category_id' => $this->categoria->id, 'pago' => true, ...$extra,
        ];
    }

    private function compra(string $ref = 'c', array $extra = []): array
    {
        return [
            'ref' => $ref, 'acao' => 'DESPESA_CARTAO', 'descricao' => 'Geladeira', 'valor_centavos' => 100000,
            'data' => '2026-10-05', 'cartao_id' => $this->cartao->id, 'category_id' => $this->categoria->id, 'parcelas' => 3, ...$extra,
        ];
    }

    private function salvar(int $id, array $itens, ?int $versao = null)
    {
        $versao ??= LoteAgente::find($id)->versao;

        return $this->putJson(self::BASE . "/lotes/{$id}/itens", ['versao' => $versao, 'itens' => $itens]);
    }

    private function previa(int $id): array
    {
        return $this->postJson(self::BASE . "/lotes/{$id}/previa")->assertOk()->json();
    }

    private function efetivar(int $id, array $previa)
    {
        return $this->postJson(self::BASE . "/lotes/{$id}/efetivar", [
            'versao' => $previa['versao'], 'codigo_confirmacao' => $previa['codigo_confirmacao'],
        ]);
    }

    private function loteEfetivado(array $itens): int
    {
        $id = $this->abrir();
        $this->salvar($id, $itens)->assertOk();
        $this->efetivar($id, $this->previa($id))->assertOk();

        return $id;
    }

    private function item(string $ref): ItemLoteAgente
    {
        return ItemLoteAgente::where('ref', $ref)->firstOrFail();
    }

    #[Test]
    public function repetir_lote_e_item_nao_duplica(): void
    {
        $id = $this->abrir();
        $this->assertSame($id, $this->abrir());

        $this->salvar($id, [$this->despesa(), $this->compra()])->assertOk()->assertJson(['alterados' => 2]);
        // Mesmo pedido com a versão antiga: nada muda e é aceito.
        $this->salvar($id, [$this->despesa(), $this->compra()], 1)->assertOk()->assertJson(['alterados' => 0]);
        $this->salvar($id, [$this->despesa('a', ['valor_centavos' => 5100])], 1)->assertStatus(409)->assertJson(['codigo' => 'VERSAO_ANTIGA']);

        $this->assertDatabaseCount('agent_batches', 1);
        $this->assertDatabaseCount('agent_batch_items', 2);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    #[Test]
    public function previa_e_efetivacao_gravam_cada_acao_uma_unica_vez(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [
            $this->despesa(),
            $this->despesa('r', ['acao' => 'RECEITA', 'descricao' => 'Salário', 'valor_centavos' => 300000]),
            ['ref' => 'p', 'acao' => 'DESPESA', 'descricao' => 'Sofá', 'valor_centavos' => 10000, 'data' => '2026-10-06',
                'conta_id' => $this->conta->id, 'category_id' => $this->categoria->id, 'parcelas' => 3, 'parcelas_pagas' => 1],
            ['ref' => 't', 'acao' => 'TRANSFERENCIA', 'descricao' => 'Guardar', 'valor_centavos' => 20000, 'data' => '2026-10-07',
                'conta_id' => $this->conta->id, 'conta_destino_id' => $this->reserva->id],
            $this->compra(),
        ])->assertOk()->assertJson(['refs_para_revisar' => []]);

        $previa = $this->previa($id);

        $conta = collect($previa['contas'])->firstWhere('conta_id', $this->conta->id);
        $this->assertSame(300000, $conta['entradas_centavos']);
        $this->assertSame(5000 + 3333 + 20000, $conta['saidas_centavos']);
        $this->assertSame(6667, $conta['a_pagar_centavos']);
        $this->assertSame(['2026-10', '2026-11', '2026-12'], array_column($previa['cartoes'], 'fatura'));
        $this->assertSame(100000, array_sum(array_column($previa['cartoes'], 'valor_centavos')));
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('invoices', 0);

        $primeira = $this->efetivar($id, $previa)->assertOk()->assertJson(['lancamentos' => 10, 'itens' => 5])->json();
        $this->efetivar($id, $previa)->assertOk()->assertJson(['efetivado_em' => $primeira['efetivado_em']]);

        $this->assertDatabaseCount('transactions', 10);
        $this->assertSame(0, Transacao::whereNull('agent_batch_item_id')->count());
        $this->assertSame(300000 - 28333, (int) round($this->conta->fresh()->saldo * 100));
        $this->assertSame(
            [33333, 33333, 33334],
            Transacao::whereNotNull('card_id')->orderBy('installment_number')->get()->map(fn (Transacao $t) => (int) round($t->amount * 100))->all()
        );
        $this->assertSame(100000, (int) round(Transacao::whereNotNull('card_id')->sum('amount') * 100));
        $this->assertSame(3, Fatura::count());
        $this->assertSame(1, Transferencia::count());
    }

    public static function itensInvalidos(): array
    {
        return [
            'conta alheia' => [['conta_id' => 'alheia']],
            'sem situação de pagamento' => [['pago' => null]],
            'cartão em despesa de conta' => [['cartao_id' => 1]],
            'valor com centavos quebrados' => [['valor_centavos' => 10.5]],
            'parcelas que não somam' => [['pago' => null, 'parcelas' => 2, 'valores_parcelas_centavos' => [1, 2]]],
        ];
    }

    #[Test]
    #[DataProvider('itensInvalidos')]
    public function item_invalido_e_recusado_e_nada_e_gravado(array $extra): void
    {
        if (($extra['conta_id'] ?? null) === 'alheia') {
            $extra['conta_id'] = Conta::factory()->create()->id;
        }

        $id = $this->abrir();
        $this->salvar($id, [$this->despesa('ok'), $this->despesa('ruim', $extra)])
            ->assertStatus(422)->assertJson(['codigo' => 'ITEM_INVALIDO', 'ref' => 'ruim']);

        $this->assertDatabaseCount('agent_batch_items', 0);
    }

    #[Test]
    public function item_com_duvida_impede_efetivar_ate_ser_decidido(): void
    {
        Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'type' => 'EXPENSE',
            'amount' => 50, 'status' => 'PAID', 'date' => '2026-10-04', 'description' => 'Feira',
        ]);
        $id = $this->abrir();
        // IMPORTAR junto com a criação não resolve uma dúvida que ninguém viu.
        $this->salvar($id, [$this->despesa('a', ['decisao' => 'IMPORTAR'])])->assertOk()->assertJson(['refs_para_revisar' => ['a']]);

        $this->assertSame('POSSIVEL_DUPLICATA', $this->item('a')->motivo_revisao);
        $previa = $this->previa($id);
        $this->assertNull($previa['codigo_confirmacao']);
        $this->efetivar($id, ['versao' => $previa['versao'], 'codigo_confirmacao' => 'x'])
            ->assertStatus(409)->assertJson(['codigo' => 'HA_ITENS_PARA_REVISAR', 'refs' => ['a']]);

        $this->salvar($id, [['ref' => 'a', 'decisao' => 'IMPORTAR']])->assertOk()->assertJson(['refs_para_revisar' => []]);
        $this->efetivar($id, $this->previa($id))->assertOk();
        $this->assertDatabaseCount('transactions', 2);
    }

    #[Test]
    public function item_repetido_no_lote_e_leitura_incerta_pedem_revisao(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa('a'), $this->despesa('b'), $this->despesa('c', ['valor_centavos' => 700, 'leitura_incerta' => true])])
            ->assertOk()->assertJson(['refs_para_revisar' => ['b', 'c']]);

        $this->assertSame('REPETIDO_NO_LOTE', $this->item('b')->motivo_revisao);
        $this->assertFalse($this->item('b')->selecionada);
        $this->assertSame('LEITURA_INCERTA', $this->item('c')->motivo_revisao);
    }

    #[Test]
    public function compra_que_cairia_em_fatura_paga_pede_revisao(): void
    {
        $this->loteEfetivado([$this->compra('c', ['parcelas' => 1])]);
        Transacao::query()->update(['status' => 'PAID', 'date' => '2026-10-20']);

        $id = $this->abrir('outro');
        $this->salvar($id, [$this->compra('x', ['valor_centavos' => 999, 'parcelas' => 1])])->assertOk();

        $this->assertSame('FATURA_JA_PAGA', $this->item('x')->motivo_revisao);
    }

    #[Test]
    public function duplicata_surgida_depois_da_analise_reabre_a_duvida(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa()])->assertOk();
        $previa = $this->previa($id);

        Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'type' => 'EXPENSE',
            'amount' => 50, 'status' => 'PAID', 'date' => '2026-10-05', 'description' => 'Feira',
        ]);

        $this->efetivar($id, $previa)->assertStatus(409)->assertJson(['codigo' => 'HA_ITENS_PARA_REVISAR']);
        $this->assertTrue($this->item('a')->revisar);
        $this->assertDatabaseCount('transactions', 1);
    }

    #[Test]
    public function codigo_vencido_ou_lote_alterado_recusam_a_efetivacao(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa()])->assertOk();
        $previa = $this->previa($id);

        $this->travel(16)->minutes();
        $this->efetivar($id, $previa)->assertStatus(409)->assertJson(['codigo' => 'CODIGO_INVALIDO']);

        $previa = $this->previa($id);
        $this->salvar($id, [['ref' => 'a', 'descricao' => 'Outra']])->assertOk();
        $this->efetivar($id, $previa)->assertStatus(409)->assertJson(['codigo' => 'VERSAO_ANTIGA']);
        $this->assertDatabaseCount('transactions', 0);
    }

    #[Test]
    public function sem_habilidade_de_efetivar_nao_grava_nem_desfaz(): void
    {
        $this->comoAgente([Habilidades::LER, Habilidades::RASCUNHO]);
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa()])->assertOk();

        $this->efetivar($id, $this->previa($id))->assertForbidden();
        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertForbidden();
        $this->assertDatabaseCount('transactions', 0);
    }

    #[Test]
    public function lote_de_outro_usuario_nao_existe_para_o_agente(): void
    {
        $id = $this->abrir();
        Sanctum::actingAs(Conta::factory()->create()->user, [Habilidades::LER, Habilidades::RASCUNHO, Habilidades::EFETIVAR]);

        $this->getJson(self::BASE . "/lotes/{$id}")->assertNotFound();
        $this->postJson(self::BASE . "/lotes/{$id}/previa")->assertNotFound();
        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertNotFound();
    }

    #[Test]
    public function desfazer_apaga_tudo_o_que_o_lote_criou_e_pode_ser_repetido(): void
    {
        $id = $this->loteEfetivado([
            $this->despesa(),
            ['ref' => 't', 'acao' => 'TRANSFERENCIA', 'descricao' => 'Guardar', 'valor_centavos' => 200, 'data' => '2026-10-07',
                'conta_id' => $this->conta->id, 'conta_destino_id' => $this->reserva->id],
            $this->compra(),
        ]);

        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertOk()->assertJson(['removidos' => 6]);
        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertOk()->assertJson(['removidos' => 6]);

        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transfers', 0);
        $this->assertSame(LoteAgente::DESFEITO, LoteAgente::find($id)->status);
    }

    #[Test]
    public function desfazer_recusa_lancamento_editado_e_nao_apaga_nada(): void
    {
        $id = $this->loteEfetivado([$this->despesa(), $this->despesa('b', ['valor_centavos' => 900])]);
        Transacao::where('amount', 9)->first()->update(['description' => 'Editada pelo usuário']);

        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")
            ->assertStatus(409)->assertJson(['codigo' => 'LANCAMENTO_ALTERADO', 'itens' => [['ref' => 'b']]]);
        $this->assertDatabaseCount('transactions', 2);
    }

    #[Test]
    public function desfazer_recusa_compra_em_fatura_com_pagamento(): void
    {
        $id = $this->loteEfetivado([$this->compra('c', ['parcelas' => 1])]);
        $fatura = Fatura::first();
        Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->reserva->id, 'card_id' => $this->cartao->id,
            'invoice_id' => $fatura->id, 'type' => 'EXPENSE', 'amount' => 1, 'status' => 'PAID', 'date' => '2026-10-20',
        ]);

        $this->postJson(self::BASE . "/lotes/{$id}/desfazer")->assertStatus(409)->assertJson(['codigo' => 'LANCAMENTO_ALTERADO']);
        $this->assertDatabaseCount('transactions', 2);
    }

    #[Test]
    public function item_editado_na_tela_so_e_sobrescrito_a_pedido(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa()])->assertOk();
        $itemId = $this->item('a')->id;

        $this->comoTela();
        $this->patchJson("/api/lotes/{$id}/itens/{$itemId}", ['descricao' => 'Feira da semana'])->assertOk();
        $this->comoAgente();

        $this->salvar($id, [$this->despesa()])->assertStatus(409)->assertJson(['codigo' => 'EDITADO_PELO_USUARIO', 'refs' => ['a']]);
        $this->salvar($id, [$this->despesa('a', ['sobrescrever_edicao_usuario' => true])])->assertOk();
        $this->assertSame('Feira', $this->item('a')->descricao);
    }

    #[Test]
    public function mudar_o_numero_de_parcelas_descarta_a_divisao_anterior(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa()])->assertOk();
        $this->salvar($id, [['ref' => 'a', 'parcelas' => 2]])->assertOk();
        $this->assertSame([2500, 2500], $this->item('a')->valoresParcelasCentavos());

        $this->salvar($id, [['ref' => 'a', 'valores_parcelas_centavos' => [3000, 2000]]])->assertOk();
        $this->salvar($id, [['ref' => 'a', 'valor_centavos' => 8000]])->assertOk();
        $this->assertSame([4000, 4000], $this->item('a')->valoresParcelasCentavos());
    }

    #[Test]
    public function tela_revisa_efetiva_e_desfaz_o_lote(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa('a', ['category_id' => null])])->assertOk()->assertJson(['refs_para_revisar' => ['a']]);
        $itemId = $this->item('a')->id;
        $this->comoTela();

        $this->getJson('/api/lotes')->assertOk()->assertJsonPath('data.0.para_revisar', 1);
        $this->patchJson("/api/lotes/{$id}/itens/{$itemId}", ['category_id' => $this->categoria->id])
            ->assertOk()->assertJsonPath('data.para_revisar', 0)->assertJsonPath('efeito.contas.0.saidas_centavos', 5000);
        $versao = LoteAgente::find($id)->versao;

        $this->postJson("/api/lotes/{$id}/efetivar", ['versao' => $versao - 1])->assertStatus(409);
        $this->postJson("/api/lotes/{$id}/efetivar", ['versao' => $versao])->assertOk()->assertJson(['lancamentos' => 1]);
        $this->deleteJson("/api/lotes/{$id}", ['versao' => $versao + 1])->assertStatus(409)->assertJson(['codigo' => 'LOTE_FINALIZADO']);
        $this->postJson("/api/lotes/{$id}/desfazer")->assertOk();
        $this->assertDatabaseCount('transactions', 0);
    }

    #[Test]
    public function lote_descartado_nao_aceita_mais_nada(): void
    {
        $id = $this->abrir();
        $this->salvar($id, [$this->despesa()])->assertOk();

        $this->deleteJson(self::BASE . "/lotes/{$id}", ['versao' => LoteAgente::find($id)->versao])->assertOk();

        $this->salvar($id, [$this->despesa('z')])->assertStatus(409)->assertJson(['codigo' => 'LOTE_FINALIZADO']);
        $this->postJson(self::BASE . "/lotes/{$id}/previa")->assertStatus(409);
    }

    #[Test]
    public function documento_de_origem_e_guardado_uma_vez_e_so_o_dono_baixa(): void
    {
        Storage::fake('local');
        $envio = fn () => $this->post(self::BASE . '/documentos', [
            'arquivo' => UploadedFile::fake()->createWithContent('recibo.pdf', '%PDF recibo'),
        ], ['Accept' => 'application/json']);

        $documento = $envio()->assertCreated()->json('data.id');
        $envio()->assertOk()->assertJson(['ja_existia' => true, 'data' => ['id' => $documento]]);

        $id = $this->postJson(self::BASE . '/lotes', ['ref_cliente' => 'com-doc', 'documento_id' => $documento])->json('data.id');
        $this->comoTela();
        $this->get("/api/lotes/{$id}/documento")->assertOk()->assertDownload('recibo.pdf');

        Sanctum::actingAs(Conta::factory()->create()->user, [Habilidades::LER, Habilidades::RASCUNHO]);
        $this->postJson(self::BASE . '/lotes', ['ref_cliente' => 'x', 'documento_id' => $documento])
            ->assertJsonValidationErrors('documento_id');
    }
}
