<?php

namespace Tests\Unit;

use App\Support\Telefone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Os mesmos casos conferidos no `formatarTelefone()` do front (resources/js/utils/contato.js):
 * a tela e o PDF/Excel têm que escrever o telefone igual.
 */
class TelefoneTest extends TestCase
{
    public static function casos(): array
    {
        return [
            'fixo SP com máscara' => ['(11) 3782-5633', '11 37825633'],
            'sem DDD com sigla' => ['SP - 37825633', '37825633'],
            'celular RJ' => ['(21) 99876-5432', '21 998765432'],
            'com DDI' => ['+55 (21) 99876-5432', '21 998765432'],
            'zero de operadora' => ['011 3782-5633', '11 37825633'],
            'só o número' => ['3782-5633', '37825633'],
            '0800' => ['0800 777 1234', '0800 7771234'],
            'dois números' => ['(11) 3782-5633 / (11) 98765-4321', '11 37825633 / 11 987654321'],
            'texto livre volta como veio' => ['Ramal 210', 'Ramal 210'],
            'vazio' => ['', ''],
            'nulo' => [null, null],
        ];
    }

    #[DataProvider('casos')]
    public function test_formata_para_exibir(?string $entrada, ?string $esperado): void
    {
        $this->assertSame($esperado, Telefone::formatar($entrada));
    }
}
