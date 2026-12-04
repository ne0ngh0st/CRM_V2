<?php

namespace App\Support;

/**
 * Telefone para EXIBIR: "DDD NÚMERO", só dígitos e um espaço — "11 37825633",
 * "21 998765432" (decisão do Tony, 2026-11-27).
 *
 * Espelho de `formatarTelefone()` em `resources/js/utils/contato.js`: a tela formata no
 * front; o PDF e o Excel, que não passam por lá, formatam aqui. Mudou um, muda o outro.
 *
 * ⚠️ O que não se reconhece volta como veio — formatar errado é pior que não formatar.
 */
final class Telefone
{
    private const DDI_BR = '55';

    public static function formatar(?string $telefone): ?string
    {
        $original = trim((string) $telefone);
        if ($original === '') {
            return $telefone;
        }

        $partes = preg_split('/\s*[\/;,|]\s*/', $original);
        if (count($partes) > 1) {
            return implode(' / ', array_map(self::formatarUm(...), $partes));
        }

        return self::formatarUm($original);
    }

    private static function formatarUm(string $texto): string
    {
        $bruto = preg_replace('/\D/', '', $texto);
        if (preg_match('/^0?800\d{7}$/', $bruto)) {
            return '0800 '.substr($bruto, -7);
        }

        $n = ltrim($bruto, '0');
        if (strlen($n) >= 12 && str_starts_with($n, self::DDI_BR)) {
            $n = substr($n, strlen(self::DDI_BR));
        }
        if (strlen($n) === 10 || strlen($n) === 11) {
            return substr($n, 0, 2).' '.substr($n, 2);
        }
        if (strlen($n) === 8 || strlen($n) === 9) {
            return $n;
        }

        return trim($texto);
    }
}
