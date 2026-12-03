<?php

namespace Tests\Feature;

use App\Http\Middleware\SomenteSessaoCompleta;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * As rotas da aplicação são só para a sessão da web e o token de login. Um token com habilidades
 * limitadas (como o de um agente) não pode alcançá-las.
 */
class TokenRestritoTest extends TestCase
{
    use RefreshDatabase;

    public static function rotas(): array
    {
        return [
            'usuário' => ['GET', '/api/user'],
            'leitura' => ['GET', '/api/categorias'],
            'escrita' => ['POST', '/api/categorias/criar'],
            'exclusão em massa' => ['DELETE', '/api/transacoes/deletar-multiplas'],
            'logout' => ['POST', '/api/logout'],
        ];
    }

    #[Test]
    #[DataProvider('rotas')]
    public function token_de_agente_recebe_403(string $metodo, string $rota): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('agente', ['agente:ler', 'agente:rascunho', 'agente:efetivar']);

        $this->withToken($token->plainTextToken)->json($metodo, $rota, ['name' => 'X', 'ids' => [1]])
            ->assertForbidden();

        $this->assertDatabaseCount('categories', 0);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    #[Test]
    public function token_sem_nenhuma_habilidade_recebe_403(): void
    {
        $token = User::factory()->create()->createToken('vazio', []);

        $this->withToken($token->plainTextToken)->getJson('/api/categorias')->assertForbidden();
    }

    #[Test]
    public function token_do_login_continua_com_acesso(): void
    {
        $user = User::factory()->create();

        $token = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->json('token');

        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/categorias')->assertOk();
    }

    #[Test]
    public function sessao_da_web_continua_com_acesso(): void
    {
        $this->actingAs(User::factory()->create(), 'web')->getJson('/api/categorias')->assertOk();
    }

    #[Test]
    public function toda_rota_autenticada_por_sanctum_tem_a_barreira(): void
    {
        $semBarreira = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($rota) => in_array('auth:sanctum', $rota->gatherMiddleware(), true))
            // A API de agente aceita token limitado; lá a barreira é a habilidade (teste abaixo).
            ->reject(fn ($rota) => str_starts_with($rota->uri(), 'api/agente/'))
            ->reject(fn ($rota) => in_array(SomenteSessaoCompleta::class, $rota->gatherMiddleware(), true))
            ->map(fn ($rota) => $rota->uri())
            ->values()
            ->all();

        $this->assertSame([], $semBarreira);
    }

    #[Test]
    public function toda_rota_da_api_de_agente_exige_uma_habilidade(): void
    {
        $rotas = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($rota) => str_starts_with($rota->uri(), 'api/agente/'));

        $this->assertNotEmpty($rotas);

        foreach ($rotas as $rota) {
            $this->assertNotEmpty(
                array_filter($rota->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'ability:agente:')),
                "Rota sem habilidade: {$rota->uri()}"
            );
        }
    }
}
