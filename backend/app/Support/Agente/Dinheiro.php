<?php

namespace App\Support\Agente;

/** Os contratos da API de agente trafegam dinheiro em centavos inteiros. */
final class Dinheiro
{
    public static function centavos(float|string|null $valor): int
    {
        return (int) round(((float) $valor) * 100);
    }
}
