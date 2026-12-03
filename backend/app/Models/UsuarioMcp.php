<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * O mesmo usuário, visto pelo OAuth do acesso remoto. É um modelo à parte porque User usa o
 * HasApiTokens do Sanctum, que não convive na mesma classe com o do Passport.
 */
class UsuarioMcp extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'users';

    protected $hidden = ['password', 'remember_token'];

    protected $casts = ['password' => 'hashed'];
}
