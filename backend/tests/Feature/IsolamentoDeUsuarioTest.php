<?php

namespace Tests\Feature;

use App\Models\Cartao;
use App\Models\Categoria;
use App\Models\Conta;
use App\Models\Orcamento;
use App\Models\Transacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Nenhum usuário grava no nome de outro nem referencia, por ID, recurso que não é seu.
 */
class IsolamentoDeUsuarioTest extends TestCase
{
    use RefreshDatabase;

    private Conta $minha;
    private Conta $alheia;
    private Categoria $categoriaAlheia;
    private Orcamento $orcamentoAlheio;
    private Cartao $cartao;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alheia = Conta::factory()->create();
        $this->minha = Conta::factory()->create();

        $this->categoriaAlheia = Categoria::create(['user_id' => $this->alheia->user_id, 'name' => 'ALHEIA']);
        $this->orcamentoAlheio = Orcamento::create([
            'user_id' => $this->alheia->user_id, 'name' => 'Alheio', 'type' => 'ONE_TIME',
        ]);
        $this->cartao = Cartao::create([
            'user_id' => $this->minha->user_id, 'account_id' => $this->minha->id,
            'name' => 'Meu cartão', 'closing_day' => 10, 'due_day' => 20, 'active' => true,
        ]);

        Sanctum::actingAs($this->minha->user, ['*']);
    }

    private function despesa(array $extra = []): array
    {
        return [
            'account_id' => $this->minha->id, 'type' => 'EXPENSE', 'amount' => 10,
            'description' => 'Mercado', 'status' => 'PAID', 'date' => '2026-10-05',
            ...$extra,
        ];
    }

    private function minhaDespesa(array $extra = []): Transacao
    {
        return Transacao::create(['user_id' => $this->minha->user_id, ...$this->despesa($extra)]);
    }

    #[Test]
    public function criar_transacao_ignora_dono_e_vinculos_enviados_no_corpo(): void
    {
        $this->postJson('/api/transacoes/criar', $this->despesa([
            'user_id' => $this->alheia->user_id,
            'fitid' => 'forjado',
            'is_initial_balance' => true,
        ]))->assertCreated();

        $criada = Transacao::latest('id')->first();

        $this->assertSame($this->minha->user_id, $criada->user_id);
        $this->assertNull($criada->fitid);
        $this->assertFalse((bool) $criada->is_initial_balance);
    }

    #[Test]
    public function editar_transacao_nao_a_transfere_para_outro_usuario(): void
    {
        $transacao = $this->minhaDespesa();

        $this->putJson("/api/transacoes/atualizar/{$transacao->id}", $this->despesa([
            'user_id' => $this->alheia->user_id,
            'description' => 'Editada',
        ]))->assertOk();

        $this->assertSame($this->minha->user_id, $transacao->fresh()->user_id);
        $this->assertSame('Editada', $transacao->fresh()->description);
    }

    #[Test]
    public function categoria_nova_informada_por_nome_continua_sendo_vinculada(): void
    {
        $this->postJson('/api/transacoes/criar', $this->despesa(['category_name' => 'Feira']))->assertCreated();

        $criada = Transacao::latest('id')->first();
        $this->assertSame('Feira', $criada->categoria->name);

        $this->putJson("/api/transacoes/atualizar/{$criada->id}", $this->despesa(['category_name' => 'Sacolão']))
            ->assertOk();

        $this->assertSame('Sacolão', $criada->fresh()->categoria->name);
    }

    #[Test]
    public function despesa_no_cartao_nao_aceita_vinculo_com_recorrencia_enviado_no_corpo(): void
    {
        $this->postJson('/api/transacoes/cartao', [
            'card_id' => $this->cartao->id, 'description' => 'Compra', 'amount' => 30,
            'accrual_date' => '2026-10-05', 'recurring_transaction_id' => 999,
        ])->assertCreated();

        $this->assertNull(Transacao::latest('id')->first()->recurring_transaction_id);
    }

    public static function recursosAlheios(): array
    {
        return [
            'conta' => ['account_id', 'alheia'],
            'categoria' => ['category_id', 'categoriaAlheia'],
            'orçamento' => ['budget_id', 'orcamentoAlheio'],
        ];
    }

    #[Test]
    #[DataProvider('recursosAlheios')]
    public function transacao_simples_e_parcelada_recusam_recurso_alheio(string $campo, string $recurso): void
    {
        $extra = [$campo => $this->{$recurso}->id];
        $transacao = $this->minhaDespesa();

        $this->postJson('/api/transacoes/criar', $this->despesa($extra))
            ->assertJsonValidationErrors($campo);

        $this->putJson("/api/transacoes/atualizar/{$transacao->id}", $this->despesa($extra))
            ->assertJsonValidationErrors($campo);

        $this->postJson('/api/transacoes/parceladas', $this->despesa([
            'installment_total' => 2,
            'parcelas' => [
                ['amount' => 5, 'status' => 'PENDING', 'due_date' => '2026-10-05'],
                ['amount' => 5, 'status' => 'PENDING', 'due_date' => '2026-11-05'],
            ],
            ...$extra,
        ]))->assertJsonValidationErrors($campo);

        $this->assertDatabaseCount('transactions', 1);
    }

    #[Test]
    public function cartao_edicao_de_valor_e_grupo_recusam_categoria_alheia(): void
    {
        $categoria = ['category_id' => $this->categoriaAlheia->id];

        $this->postJson('/api/transacoes/cartao', [
            'card_id' => $this->cartao->id, 'description' => 'Compra', 'amount' => 30,
            'accrual_date' => '2026-10-05', 'budget_id' => $this->orcamentoAlheio->id, ...$categoria,
        ])->assertJsonValidationErrors(['category_id', 'budget_id']);

        $transacao = $this->minhaDespesa();

        $this->putJson("/api/transacoes/{$transacao->id}/valor", ['amount' => 10, ...$categoria])
            ->assertJsonValidationErrors('category_id');

        $this->putJson('/api/transacoes/grupos/qualquer', $categoria)
            ->assertJsonValidationErrors('category_id');
    }

    #[Test]
    public function recorrencia_recusa_conta_alheia(): void
    {
        $this->postJson('/api/recorrencias/criar', [
            'account_id' => $this->alheia->id, 'type' => 'EXPENSE', 'description' => 'Aluguel',
            'amount' => 100, 'default_status' => 'PENDING', 'frequency' => 'MONTHLY',
            'day_of_month' => 5, 'start_date' => '2026-10-05',
        ])->assertJsonValidationErrors('account_id');

        $this->assertDatabaseCount('recurring_transactions', 0);
    }

    private function extrato(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'extrato.ofx',
            file_get_contents(base_path('tests/Fixtures/Ofx/checking_sgml_v1.ofx'))
        );
    }

    #[Test]
    public function importacao_ofx_recusa_conta_alheia_no_envio(): void
    {
        $this->postJson('/api/importacoes-ofx', ['arquivo' => $this->extrato(), 'conta_id' => $this->alheia->id])
            ->assertJsonValidationErrors('conta_id');

        $this->assertDatabaseCount('ofx_imports', 0);
    }

    #[Test]
    #[DataProvider('recursosAlheios')]
    public function revisao_ofx_recusa_recurso_alheio(string $campo, string $recurso): void
    {
        $id = $this->postJson('/api/importacoes-ofx', ['arquivo' => $this->extrato(), 'conta_id' => $this->minha->id])
            ->assertCreated()
            ->json('data.id');
        $itemId = \App\Models\OfxImportItem::where('ofx_import_id', $id)->value('id');
        $extra = [$campo => $this->{$recurso}->id];

        $this->patchJson("/api/importacoes-ofx/{$id}/itens/{$itemId}", $extra)
            ->assertJsonValidationErrors($campo);

        $this->patchJson("/api/importacoes-ofx/{$id}/itens/em-massa", ['ids' => [$itemId], ...$extra])
            ->assertJsonValidationErrors($campo);
    }

    #[Test]
    public function regra_ofx_recusa_categoria_orcamento_e_importacao_alheios(): void
    {
        $importacaoAlheia = \App\Models\OfxImport::create([
            'user_id' => $this->alheia->user_id, 'account_id' => $this->alheia->id,
            'original_filename' => 'a.ofx', 'file_hash' => str_repeat('a', 64),
        ]);

        $this->postJson('/api/regras-importacao-ofx/criar', [
            'descricao_contains' => 'UBER',
            'category_id' => $this->categoriaAlheia->id,
            'budget_id' => $this->orcamentoAlheio->id,
            'ofx_import_id' => $importacaoAlheia->id,
        ])->assertJsonValidationErrors(['category_id', 'budget_id', 'ofx_import_id']);

        $this->assertDatabaseCount('ofx_import_rules', 0);
    }

    #[Test]
    #[DataProvider('filtrosDeRelatorio')]
    public function fluxo_de_caixa_recusa_filtro_com_recurso_alheio(string $campo, string $recurso): void
    {
        $this->getJson('/api/relatorios/fluxo-de-caixa?' . http_build_query([
            'data_inicial' => '2026-10-01', 'data_final' => '2026-10-31', $campo => $this->{$recurso}->id,
        ]))->assertJsonValidationErrors($campo);
    }

    public static function filtrosDeRelatorio(): array
    {
        return [
            'categoria' => ['category_id', 'categoriaAlheia'],
            'orçamento' => ['budget_id', 'orcamentoAlheio'],
        ];
    }

    #[Test]
    public function transacao_inexistente_responde_como_a_alheia_em_vez_de_quebrar(): void
    {
        $this->getJson('/api/transacoes/999999')->assertForbidden();
        $this->putJson('/api/transacoes/atualizar/999999', $this->despesa())->assertForbidden();
    }
}
