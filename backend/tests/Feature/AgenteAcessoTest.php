<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Conta;
use App\Models\OfxImport;
use App\Models\OperacaoAgente;
use App\Models\Transacao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AgenteAcessoTest extends TestCase
{
    use RefreshDatabase;

    private Conta $conta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conta = Conta::factory()->create();
    }

    private function criarToken(bool $podeEfetivar = false): array
    {
        Sanctum::actingAs($this->conta->user, ['*']);
        $resposta = $this->postJson('/api/tokens-agente', ['nome' => 'Claude', 'pode_efetivar' => $podeEfetivar])
            ->assertCreated();
        $this->app['auth']->forgetGuards();

        return [$resposta->json('token'), $resposta->json('data.id')];
    }

    #[Test]
    public function token_criado_pela_tela_le_o_contexto_e_expira_em_90_dias(): void
    {
        $this->travelTo('2026-12-03 10:00:00');
        [$token] = $this->criarToken();

        $this->withToken($token)->getJson('/api/agente/v1/contexto')
            ->assertOk()
            ->assertJsonPath('pode_efetivar', false)
            ->assertJsonPath('contas.0.id', $this->conta->id);

        $this->app['auth']->forgetGuards();
        $this->travelTo('2027-03-04 10:00:00');
        $this->withToken($token)->getJson('/api/agente/v1/contexto')->assertUnauthorized();
    }

    #[Test]
    public function token_de_agente_nao_cria_token_nem_usa_as_rotas_da_tela(): void
    {
        [$token] = $this->criarToken(true);

        $this->withToken($token)->postJson('/api/tokens-agente', ['nome' => 'x', 'pode_efetivar' => true])->assertForbidden();
        $this->withToken($token)->getJson('/api/contas')->assertForbidden();
    }

    #[Test]
    public function sem_habilidade_de_efetivar_a_efetivacao_e_recusada(): void
    {
        [$token] = $this->criarToken(false);

        $this->withToken($token)->postJson('/api/agente/v1/ofx/1/efetivar', ['versao' => 1, 'codigo_confirmacao' => 'x'])
            ->assertForbidden();
    }

    #[Test]
    public function token_revogado_deixa_de_funcionar_e_a_listagem_nao_mostra_o_token_do_login(): void
    {
        $this->conta->user->createToken('main');
        [$token, $id] = $this->criarToken();

        Sanctum::actingAs($this->conta->user, ['*']);
        $this->getJson('/api/tokens-agente')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.token');

        // Quem não é dono não revoga.
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->deleteJson("/api/tokens-agente/{$id}")->assertNotFound();

        Sanctum::actingAs($this->conta->user, ['*']);
        $this->deleteJson("/api/tokens-agente/{$id}")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/agente/v1/contexto')->assertUnauthorized();
    }

    #[Test]
    public function leitura_mostra_so_dados_do_dono_em_centavos_e_registra_a_operacao(): void
    {
        $alheia = Conta::factory()->create();
        Categoria::create(['user_id' => $alheia->user_id, 'name' => 'ALHEIA']);

        foreach ([$this->conta, $alheia] as $conta) {
            Transacao::create([
                'user_id' => $conta->user_id, 'account_id' => $conta->id, 'type' => 'EXPENSE', 'amount' => 42.5,
                'description' => 'Mercado', 'status' => 'PAID', 'date' => '2026-10-05',
            ]);
        }

        [$token] = $this->criarToken();

        $this->withToken($token)->getJson('/api/agente/v1/contexto')->assertJsonCount(1, 'contas')->assertJsonCount(0, 'categorias');
        $this->withToken($token)->getJson('/api/agente/v1/lancamentos?valor_centavos=4250&data_inicial=2026-10-01&data_final=2026-10-31')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.valor_centavos', 4250);

        $this->assertSame(2, OperacaoAgente::where('user_id', $this->conta->user_id)->where('token_name', 'Claude')->count());
    }

    #[Test]
    public function importacao_de_outro_usuario_nao_e_visivel(): void
    {
        $alheia = Conta::factory()->create();
        $importacao = OfxImport::create([
            'user_id' => $alheia->user_id, 'account_id' => $alheia->id,
            'original_filename' => 'a.ofx', 'file_hash' => str_repeat('a', 64),
        ]);
        [$token] = $this->criarToken(true);

        $this->withToken($token)->getJson("/api/agente/v1/ofx/{$importacao->id}")->assertNotFound();
        $this->withToken($token)->postJson("/api/agente/v1/ofx/{$importacao->id}/previa")->assertNotFound();
        $this->withToken($token)->postJson("/api/agente/v1/ofx/{$importacao->id}/efetivar", ['versao' => 1, 'codigo_confirmacao' => 'x'])
            ->assertNotFound();
    }
}
