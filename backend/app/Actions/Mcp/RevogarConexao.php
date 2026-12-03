<?php

namespace App\Actions\Mcp;

use App\Models\ConexaoAgente;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

class RevogarConexao
{
    /** Derruba tudo o que daria acesso de novo: tokens, renovações e códigos ainda não trocados. */
    public static function executar(ConexaoAgente $conexao): void
    {
        DB::transaction(function () use ($conexao) {
            $doAplicativo = ['user_id' => $conexao->user_id, 'client_id' => $conexao->client_id];
            $tokens = Passport::token()->newQuery()->where($doAplicativo);

            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', (clone $tokens)->pluck('id'))
                ->update(['revoked' => true]);
            $tokens->update(['revoked' => true]);
            Passport::authCode()->newQuery()->where($doAplicativo)->update(['revoked' => true]);

            $conexao->delete();
        });
    }
}
