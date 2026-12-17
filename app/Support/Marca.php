<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Qual arquivo de logo Autopel o sistema usa hoje.
 *
 * Único lugar que decide isso (Regra de ouro nº 8): navbar, login, gaveta do celular,
 * folha e PDF do orçamento, PDFs de bobina/etiqueta, e-mails. Quem precisa do logo pede
 * aqui; ninguém escreve `images/autopel-logo*.png` na mão.
 *
 * Época de Natal: o logo ganha um gorro (`scripts/gerar-logo-natal.php`). Liga sozinho
 * de 1º/12 a 6/01 (Dia de Reis) e desliga sozinho, sem deploy. `MARCA_NATAL=true|false`
 * no `.env` força um dos dois (vazio = automático).
 */
class Marca
{
    /** Caminho relativo a `public/` do logo colorido (fundo claro). */
    public static function logo(): string
    {
        return self::natal() ? 'images/autopel-logo-natal.png' : 'images/autopel-logo.png';
    }

    /** Caminho relativo a `public/` do logo branco (fundo escuro). */
    public static function logoBranco(): string
    {
        return self::natal() ? 'images/autopel-logo-white-natal.png' : 'images/autopel-logo-white.png';
    }

    /** Caminho absoluto no disco, ou null se o arquivo não existir (a view cai para texto). */
    public static function arquivo(string $relativo): ?string
    {
        $caminho = public_path($relativo);

        return file_exists($caminho) ? $caminho : null;
    }

    public static function natal(?Carbon $hoje = null): bool
    {
        $forcado = config('marca.natal');
        if ($forcado !== null && $forcado !== '') {
            return filter_var($forcado, FILTER_VALIDATE_BOOL);
        }

        $hoje ??= Carbon::now();

        return $hoje->month === 12 || ($hoje->month === 1 && $hoje->day <= 6);
    }
}
