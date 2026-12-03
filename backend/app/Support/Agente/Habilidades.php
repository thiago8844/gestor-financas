<?php

namespace App\Support\Agente;

/** Habilidades dos tokens de agente. Um token de agente nunca recebe `*`. */
final class Habilidades
{
    public const LER = 'agente:ler';
    public const RASCUNHO = 'agente:rascunho';
    public const EFETIVAR = 'agente:efetivar';

    /** @return string[] */
    public static function paraNovoToken(bool $podeEfetivar): array
    {
        return $podeEfetivar ? [self::LER, self::RASCUNHO, self::EFETIVAR] : [self::LER, self::RASCUNHO];
    }
}
