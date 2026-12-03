<?php

namespace App\Providers;

use App\Http\Controllers\Mcp\EntrarController;
use App\Http\Middleware\ConexaoRemotaMcp;
use App\Http\Middleware\SemMoldura;
use App\Mcp\ServidorGestor;
use App\Models\ConexaoAgente;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

/** Acesso remoto de agentes. Com MCP_REMOTO_ATIVO desligado, nenhuma rota dele existe. */
class McpRemotoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::$deviceCodeGrantEnabled = false;

        // Atribuição (e não ignoreRoutes) porque a propriedade é estática e sobrevive entre testes.
        Passport::$registersRoutes = (bool) config('mcp_remoto.ativo');
    }

    public function boot(): void
    {
        if (!config('mcp_remoto.ativo')) {
            return;
        }

        // Atrás do proxy da hospedagem o pedido chega em http; os endereços do OAuth precisam ser https.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::authorizationView('mcp.autorizar');

        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(120)->by($request->user('mcp')?->getAuthIdentifier() ?: $request->ip()));
        RateLimiter::for('mcp-entrar', fn (Request $request) => [
            Limit::perMinute(5)->by(mb_strtolower((string) $request->input('email')) . '|' . $request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        Event::listen(AccessTokenCreated::class, function (AccessTokenCreated $evento) {
            if ($evento->userId !== null) {
                ConexaoAgente::paraCliente((int) $evento->userId, $evento->clientId);
            }
        });

        $this->rotas();
    }

    private function rotas(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Mcp::oauthRoutes(registration: false);
        Route::post('/oauth/register', OAuthRegisterController::class)
            ->middleware('throttle:10,1')
            ->name('mcp.oauth.register');

        Route::middleware(['web', SemMoldura::class])->group(function () {
            Route::get('/oauth/entrar', [EntrarController::class, 'formulario'])->name('mcp.entrar');
            Route::post('/oauth/entrar', [EntrarController::class, 'entrar'])->middleware('throttle:mcp-entrar');
        });

        Mcp::web('/mcp', ServidorGestor::class)->middleware(['auth:mcp', ConexaoRemotaMcp::class, 'throttle:mcp']);
    }
}
