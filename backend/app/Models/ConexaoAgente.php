<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\Client;

/** Aplicativo remoto autorizado pelo usuário. Nasce sem permissão de efetivar. */
class ConexaoAgente extends Model
{
    protected $table = 'agent_connections';
    protected $guarded = ['id'];
    protected $casts = ['pode_efetivar' => 'boolean', 'last_used_at' => 'datetime'];

    public static function paraCliente(int $userId, string $clientId): self
    {
        return self::firstOrCreate(
            ['user_id' => $userId, 'client_id' => $clientId],
            ['client_name' => Client::find($clientId)?->name ?? 'Aplicativo remoto', 'pode_efetivar' => false],
        );
    }
}
