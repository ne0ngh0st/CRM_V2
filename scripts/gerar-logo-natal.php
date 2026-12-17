<?php

/**
 * Gera as versões de Natal do logo Autopel: o mesmo logo com um gorro de Papai Noel
 * em cima do "A" e caindo para a direita, por cima do "u".
 *
 *   public/images/autopel-logo.png        → public/images/autopel-logo-natal.png
 *   public/images/autopel-logo-white.png  → public/images/autopel-logo-white-natal.png
 *
 * O gorro cabe DENTRO do retângulo do logo original (o "A" tem ~48 px livres em cima e
 * o "u" começa mais baixo), então a proporção não muda e nenhum `h-8` do layout precisa
 * de ajuste. Quem escolhe qual arquivo usar é `App\Support\Marca`, não este script.
 *
 * Desenhado em 4x e reduzido no fim: o GD não suaviza polígono, a redução faz esse papel.
 *
 * Uso (no container — o host não tem PHP):
 *   docker compose run --rm --no-deps app php scripts/gerar-logo-natal.php
 */

const ESCALA = 4;

$raiz = dirname(__DIR__) . '/public/images/';

foreach (['autopel-logo' => 'autopel-logo-natal', 'autopel-logo-white' => 'autopel-logo-white-natal'] as $origem => $destino) {
    $logo = imagecreatefrompng($raiz . $origem . '.png');
    imagealphablending($logo, true);
    imagesavealpha($logo, true);

    $gorro = desenharGorro(imagesx($logo), imagesy($logo));
    imagecopy($logo, $gorro, 0, 0, 0, 0, imagesx($logo), imagesy($logo));

    imagepng($logo, $raiz . $destino . '.png', 9);
    echo "gerado: public/images/{$destino}.png\n";
}

/** Gorro em camada transparente do tamanho do logo (coordenadas do logo de 1392x502). */
function desenharGorro(int $largura, int $altura): GdImage
{
    $s = ESCALA;
    $img = imagecreatetruecolor($largura * $s, $altura * $s);
    imagealphablending($img, false);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
    imagesavealpha($img, true);
    imagealphablending($img, true);

    $vermelho = imagecolorallocate($img, 0xC8, 0x10, 0x2E);
    $sombra = imagecolorallocate($img, 0x9B, 0x0C, 0x23);
    $pelo = imagecolorallocate($img, 0xFF, 0xFF, 0xFF);
    $contorno = imagecolorallocate($img, 0xC9, 0xCD, 0xD2);
    $peloSombra = imagecolorallocate($img, 0xE6, 0xE9, 0xEC);

    // Corpo: borda esquerda sobe alto e cai para a direita até a ponta; a direita é curta.
    $ponta = [300, 78];
    $esquerda = bezier([62, 114], [64, -40], $ponta);
    $direita = array_reverse(bezier([184, 100], [206, 52], $ponta));
    poligono($img, array_merge($esquerda, $direita), $vermelho, $s);

    // Dobra mais escura do lado de dentro, para o gorro não parecer um recorte chapado.
    $dobra = array_merge(
        bezier([142, 104], [172, 50], $ponta),
        array_reverse(bezier([184, 100], [206, 52], $ponta)),
    );
    poligono($img, $dobra, $sombra, $s);

    // Aba de pelo, levemente inclinada (subindo para a direita), com contorno cinza claro
    // para não sumir sobre fundo branco no logo colorido.
    $aba = capsula([122, 112], 148, 38, -8);
    poligono($img, capsula([122, 112], 154, 44, -8), $contorno, $s);
    poligono($img, $aba, $pelo, $s);
    poligono($img, capsula([125, 119], 128, 12, -8), $peloSombra, $s);

    // Pompom na ponta.
    imagefilledellipse($img, (int) (304 * $s), (int) (84 * $s), 66 * $s, 66 * $s, $contorno);
    imagefilledellipse($img, (int) (304 * $s), (int) (84 * $s), 58 * $s, 58 * $s, $pelo);
    imagefilledellipse($img, (int) (308 * $s), (int) (90 * $s), 34 * $s, 30 * $s, $peloSombra);
    imagefilledellipse($img, (int) (300 * $s), (int) (79 * $s), 40 * $s, 36 * $s, $pelo);

    $final = imagecreatetruecolor($largura, $altura);
    imagealphablending($final, false);
    imagesavealpha($final, true);
    imagecopyresampled($final, $img, 0, 0, 0, 0, $largura, $altura, $largura * $s, $altura * $s);

    return $final;
}

/** @return list<array{0: float, 1: float}> curva quadrática de $a a $c, controle em $b. */
function bezier(array $a, array $b, array $c, int $passos = 40): array
{
    $pontos = [];
    for ($i = 0; $i <= $passos; $i++) {
        $t = $i / $passos;
        $u = 1 - $t;
        $pontos[] = [
            $u * $u * $a[0] + 2 * $u * $t * $b[0] + $t * $t * $c[0],
            $u * $u * $a[1] + 2 * $u * $t * $b[1] + $t * $t * $c[1],
        ];
    }

    return $pontos;
}

/** Retângulo de pontas redondas centrado em $c, girado $graus. */
function capsula(array $c, float $largura, float $altura, float $graus): array
{
    $r = $altura / 2;
    $meio = $largura / 2 - $r;
    $pontos = [];
    for ($i = 0; $i <= 20; $i++) {
        $ang = -M_PI / 2 + M_PI * $i / 20;
        $pontos[] = [$meio + $r * cos($ang), $r * sin($ang)];
    }
    for ($i = 0; $i <= 20; $i++) {
        $ang = M_PI / 2 + M_PI * $i / 20;
        $pontos[] = [-$meio + $r * cos($ang), $r * sin($ang)];
    }

    $rad = deg2rad($graus);
    return array_map(fn ($p) => [
        $c[0] + $p[0] * cos($rad) - $p[1] * sin($rad),
        $c[1] + $p[0] * sin($rad) + $p[1] * cos($rad),
    ], $pontos);
}

function poligono(GdImage $img, array $pontos, int $cor, int $s): void
{
    $plano = [];
    foreach ($pontos as [$x, $y]) {
        $plano[] = (int) round($x * $s);
        $plano[] = (int) round($y * $s);
    }
    imagefilledpolygon($img, $plano, $cor);
}
