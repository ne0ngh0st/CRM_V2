<?php

namespace Tests\Unit;

use App\Support\Marca;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MarcaTest extends TestCase
{
    public function test_natal_liga_sozinho_de_dezembro_ate_reis(): void
    {
        config(['marca.natal' => null]);

        $this->assertFalse(Marca::natal(Carbon::create(2026, 11, 30)));
        $this->assertTrue(Marca::natal(Carbon::create(2026, 12, 1)));
        $this->assertTrue(Marca::natal(Carbon::create(2027, 1, 6)));
        $this->assertFalse(Marca::natal(Carbon::create(2027, 1, 7)));
    }

    public function test_env_forca_os_dois_sentidos(): void
    {
        config(['marca.natal' => 'false']);
        $this->assertFalse(Marca::natal(Carbon::create(2026, 12, 24)));

        config(['marca.natal' => 'true']);
        $this->assertTrue(Marca::natal(Carbon::create(2026, 7, 1)));
    }

    public function test_os_arquivos_de_natal_existem(): void
    {
        config(['marca.natal' => 'true']);

        $this->assertNotNull(Marca::arquivo(Marca::logo()));
        $this->assertNotNull(Marca::arquivo(Marca::logoBranco()));
        $this->assertStringContainsString('natal', Marca::logo());
    }
}
