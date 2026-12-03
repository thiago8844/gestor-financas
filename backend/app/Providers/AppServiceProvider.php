<?php

namespace App\Providers;

use App\Models\Notificacao;
use App\Models\User;
use App\Observers\NotificacaoObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            return config('app.frontend_url') . "/password-reset/$token?email={$notifiable->getEmailForPasswordReset()}";
        });

        Notificacao::observe(NotificacaoObserver::class);

        RateLimiter::for('agente', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));

        Gate::define('use-ai-chatbot', function (User $user) {
            return (bool) $user->can_use_ai;
        });
    }
}
