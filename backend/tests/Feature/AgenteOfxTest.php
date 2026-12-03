<?php

namespace Tests\Feature;

use App\Enums\OfxImportItemStatus;
use App\Models\Categoria;
use App\Models\Conta;
use App\Models\DocumentoAgente;
use App\Models\OfxImport;
use App\Models\OfxImportItem;
use App\Models\Transacao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Extrato de referência (checking_sgml_v1.ofx): saída de 38,00 em 05/08 e entrada de 1.500,00 em 10/08.
 */
class AgenteOfxTest extends TestCase
{
    use RefreshDatabase;

    private Conta $conta;
    private Categoria $categoria;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->conta = Conta::factory()->create();
        $this->categoria = Categoria::create(['user_id' => $this->conta->user_id, 'name' => 'GERAL']);
        $token = $this->conta->user->createToken('Claude', ['agente:ler', 'agente:rascunho', 'agente:efetivar']);
        $this->withToken($token->plainTextToken);
    }

    private function arquivo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('extrato.ofx', file_get_contents(base_path('tests/Fixtures/Ofx/checking_sgml_v1.ofx')));
    }

    private function importar(array $extra = [])
    {
        return $this->post('/api/agente/v1/ofx', ['arquivo' => $this->arquivo(), 'conta_id' => $this->conta->id, ...$extra], ['Accept' => 'application/json']);
    }

    private function item(string $fitid): OfxImportItem
    {
        return OfxImportItem::where('fitid', $fitid)->firstOrFail();
    }

    private function categorizarTudo(OfxImport $import): void
    {
        $this->patchJson("/api/agente/v1/ofx/{$import->id}/itens", [
            'versao' => $import->fresh()->versao,
            'itens' => $import->itens()->pluck('id')->map(fn ($id) => ['id' => $id, 'category_id' => $this->categoria->id])->all(),
        ])->assertOk();
    }

    private function previa(OfxImport $import)
    {
        return $this->postJson("/api/agente/v1/ofx/{$import->id}/previa");
    }

    #[Test]
    public function importar_cria_rascunho_analisado_sem_gravar_dinheiro_e_reenviar_devolve_o_mesmo(): void
    {
        $id = $this->importar()->assertCreated()->assertJsonPath('data.para_revisar', 2)->json('data.id');

        $this->assertSame(0, Transacao::count());
        $this->assertSame('SEM_CATEGORIA', $this->item('2026080500001')->motivo_revisao);
        $this->assertSame(1, DocumentoAgente::count());

        $this->importar()->assertOk()->assertJsonPath('ja_existia', true)->assertJsonPath('data.id', $id);
        $this->assertSame(1, OfxImport::count());
    }

    #[Test]
    public function conta_nao_identificada_devolve_codigo_e_as_contas(): void
    {
        $this->post('/api/agente/v1/ofx', ['arquivo' => $this->arquivo()], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('codigo', 'CONTA_NAO_IDENTIFICADA')
            ->assertJsonPath('contas.0.id', $this->conta->id);
    }

    #[Test]
    public function linha_que_ja_existe_no_app_e_desmarcada_e_mostra_o_candidato(): void
    {
        $existente = Transacao::create([
            'user_id' => $this->conta->user_id, 'account_id' => $this->conta->id, 'type' => 'EXPENSE', 'amount' => 38,
            'description' => 'João', 'status' => 'PAID', 'date' => '2026-08-04',
        ]);

        $this->importar()->assertCreated();

        $item = $this->item('2026080500001');
        $this->assertSame('POSSIVEL_DUPLICATA', $item->motivo_revisao);
        $this->assertTrue($item->revisar);
        $this->assertFalse($item->selecionada);
        $this->assertSame($existente->id, $item->candidatos[0]['id']);
    }

    #[Test]
    public function duvida_aberta_bloqueia_a_previa_e_a_efetivacao(): void
    {
        $import = OfxImport::find($this->importar()->json('data.id'));

        $this->previa($import)->assertOk()->assertJsonPath('codigo_confirmacao', null)->assertJsonPath('contagens.revisar', 2);

        $this->postJson("/api/agente/v1/ofx/{$import->id}/efetivar", ['versao' => $import->fresh()->versao, 'codigo_confirmacao' => 'x.y'])
            ->assertStatus(409)->assertJsonPath('codigo', 'HA_ITENS_PARA_REVISAR');

        $this->assertSame(0, Transacao::count());
    }

    #[Test]
    public function efetivar_grava_uma_vez_e_repetir_devolve_o_mesmo_resultado(): void
    {
        $import = OfxImport::find($this->importar()->json('data.id'));
        $this->categorizarTudo($import);

        $previa = $this->previa($import)->assertOk()
            ->assertJsonPath('contagens.importar', 2)
            ->assertJsonPath('contas.0.saidas_centavos', 3800)
            ->assertJsonPath('contas.0.entradas_centavos', 150000)
            ->assertJsonPath('contas.0.saldo_depois_centavos', 146200);
        $this->assertSame(0, Transacao::count());

        $pedido = ['versao' => $previa->json('versao'), 'codigo_confirmacao' => $previa->json('codigo_confirmacao')];

        foreach (range(1, 2) as $tentativa) {
            $this->postJson("/api/agente/v1/ofx/{$import->id}/efetivar", $pedido)
                ->assertOk()->assertJsonPath('status', 'CONFIRMED')->assertJsonPath('importadas', 2);
        }

        $this->assertSame(2, Transacao::count());
    }

    #[Test]
    public function codigo_de_antes_de_uma_mudanca_ou_vencido_e_recusado(): void
    {
        $import = OfxImport::find($this->importar()->json('data.id'));
        $this->categorizarTudo($import);
        $previa = $this->previa($import);
        $pedido = ['versao' => $previa->json('versao'), 'codigo_confirmacao' => $previa->json('codigo_confirmacao')];

        $this->travel(16)->minutes();
        $this->postJson("/api/agente/v1/ofx/{$import->id}/efetivar", $pedido)->assertStatus(409)->assertJsonPath('codigo', 'CODIGO_INVALIDO');
        $this->travelBack();

        $this->patchJson("/api/agente/v1/ofx/{$import->id}/itens", [
            'versao' => $pedido['versao'], 'itens' => [['id' => $this->item('2026080500001')->id, 'decisao' => 'IGNORAR']],
        ])->assertOk();

        $this->postJson("/api/agente/v1/ofx/{$import->id}/efetivar", $pedido)->assertStatus(409)->assertJsonPath('codigo', 'VERSAO_ANTIGA');
        $this->assertSame(0, Transacao::count());
    }

    #[Test]
    public function versao_antiga_e_recusada_so_quando_algo_mudaria(): void
    {
        $import = OfxImport::find($this->importar()->json('data.id'));
        $versao = $import->versao;
        $item = $this->item('2026080500001');
        $url = "/api/agente/v1/ofx/{$import->id}/itens";
        $pedido = ['versao' => $versao, 'itens' => [['id' => $item->id, 'category_id' => $this->categoria->id]]];

        $this->patchJson($url, $pedido)->assertOk()->assertJsonPath('alteradas', 1);
        $this->patchJson($url, $pedido)->assertOk()->assertJsonPath('alteradas', 0);
        $this->patchJson($url, ['versao' => $versao, 'itens' => [['id' => $item->id, 'descricao' => 'Outra']]])
            ->assertStatus(409)->assertJsonPath('codigo', 'VERSAO_ANTIGA');
    }

    #[Test]
    public function edicao_do_usuario_na_tela_sobrevive_ao_agente_e_a_regra(): void
    {
        $import = OfxImport::find($this->importar()->json('data.id'));
        $item = $this->item('2026080500001');
        $token = $this->conta->user->createToken('Claude 2', ['agente:ler', 'agente:rascunho'])->plainTextToken;

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        Sanctum::actingAs($this->conta->user, ['*']);
        $this->patchJson("/api/importacoes-ofx/{$import->id}/itens/{$item->id}", ['descricao' => 'Minha descrição'])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token);
        $versao = $import->fresh()->versao;

        $this->patchJson("/api/agente/v1/ofx/{$import->id}/itens", ['versao' => $versao, 'itens' => [['id' => $item->id, 'descricao' => 'Do agente']]])
            ->assertStatus(409)->assertJsonPath('codigo', 'EDITADO_PELO_USUARIO');

        $this->postJson("/api/agente/v1/ofx/{$import->id}/regras", ['descricao_contains' => 'JOAO', 'descricao' => 'Da regra'])
            ->assertOk()->assertJsonCount(0, 'linhas_alcancadas');

        $this->assertSame('Minha descrição', $item->fresh()->descricao);
    }

    #[Test]
    public function regra_preenche_categoria_resolve_a_duvida_e_nao_se_duplica(): void
    {
        $import = OfxImport::find($this->importar()->json('data.id'));
        $pedido = ['descricao_contains' => 'JOAO', 'category_id' => $this->categoria->id];

        $this->postJson("/api/agente/v1/ofx/{$import->id}/regras", $pedido)->assertOk()->assertJsonPath('ja_existia', false);
        $this->postJson("/api/agente/v1/ofx/{$import->id}/regras", $pedido)->assertOk()->assertJsonPath('ja_existia', true);

        $this->assertDatabaseCount('ofx_import_rules', 1);
        $this->assertFalse($this->item('2026080500001')->revisar);
        $this->assertTrue($this->item('2026081000002')->revisar);
    }

    #[Test]
    public function categoria_com_o_mesmo_nome_e_reaproveitada(): void
    {
        $this->postJson('/api/agente/v1/categorias', ['nome' => ' geral '])->assertOk()->assertJsonPath('id', $this->categoria->id);
        $this->postJson('/api/agente/v1/categorias', ['nome' => 'Pet'])->assertCreated()->assertJsonPath('nome', 'PET');
    }

    #[Test]
    public function reabrir_do_zero_limpa_as_marcas_e_exige_nova_analise(): void
    {
        $import = OfxImport::find($this->importar()->json('data.id'));
        $this->categorizarTudo($import);
        $previa = $this->previa($import);
        $this->postJson("/api/agente/v1/ofx/{$import->id}/efetivar", [
            'versao' => $previa->json('versao'), 'codigo_confirmacao' => $previa->json('codigo_confirmacao'),
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        Sanctum::actingAs($this->conta->user, ['*']);
        $this->postJson("/api/importacoes-ofx/{$import->id}/desfazer")->assertOk();
        $this->postJson("/api/importacoes-ofx/{$import->id}/reabrir", ['modo' => 'zerar'])->assertOk();

        $import->refresh();
        $this->assertNull($import->analisada_at);
        $this->assertSame(0, $import->itens()->whereNotNull('motivo_revisao')->count());
        $this->assertSame(2, $import->itens()->where('status', OfxImportItemStatus::PENDENTE)->count());
    }
}
