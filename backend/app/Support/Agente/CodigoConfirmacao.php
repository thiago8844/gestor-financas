<?php

namespace App\Support\Agente;

/**
 * Código assinado que amarra a efetivação ao que foi mostrado na prévia: usuário, token, alvo,
 * versão do rascunho e linhas selecionadas. Vale 15 minutos.
 */
final class CodigoConfirmacao
{
    public const VALIDADE_MINUTOS = 15;

    public static function emitir(int $userId, ?int $tokenId, string $alvo, int $versao, array $ids): string
    {
        $corpo = self::base64(json_encode([
            'u' => $userId, 't' => $tokenId, 'a' => $alvo, 'v' => $versao,
            's' => self::resumo($ids), 'e' => now()->addMinutes(self::VALIDADE_MINUTOS)->getTimestamp(),
        ]));

        return $corpo . '.' . self::assinar($corpo);
    }

    public static function confere(string $codigo, int $userId, ?int $tokenId, string $alvo, int $versao, array $ids): bool
    {
        [$corpo, $assinatura] = array_pad(explode('.', $codigo, 2), 2, '');

        if (!hash_equals(self::assinar($corpo), $assinatura)) {
            return false;
        }

        $dados = json_decode(base64_decode(strtr($corpo, '-_', '+/')), true);

        return $dados['e'] >= now()->getTimestamp()
            && $dados['u'] === $userId && $dados['t'] === $tokenId && $dados['a'] === $alvo
            && $dados['v'] === $versao && $dados['s'] === self::resumo($ids);
    }

    private static function resumo(array $ids): string
    {
        sort($ids);

        return hash('sha256', implode(',', $ids));
    }

    private static function assinar(string $corpo): string
    {
        return hash_hmac('sha256', $corpo, (string) config('app.key'));
    }

    private static function base64(string $texto): string
    {
        return rtrim(strtr(base64_encode($texto), '+/', '-_'), '=');
    }
}
