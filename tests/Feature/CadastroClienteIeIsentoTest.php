<?php

namespace Tests\Feature;

use App\Models\ClienteParaCadastro;
use App\Models\User;
use App\Models\VendedorPerfil;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cadastro de cliente: flag "Isento" para quem não tem inscrição estadual.
 */
class CadastroClienteIeIsentoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Mail::fake();
    }

    private function vendedor(): User
    {
        $user = User::factory()->create();
        $user->assignRole('vendedor');
        VendedorPerfil::create(['user_id' => $user->id, 'cod_vendedor' => '010617']);

        return $user;
    }

    private function dados(array $extra = []): array
    {
        return array_merge([
            'cnpj_faturamento' => '16.729.628/0001-62',
            'inscricao_estadual' => '',
            'razao_social' => 'KNTT COMERCIO LTDA',
            'condicao_pagamento' => '28 DDL',
            'grupo_vendas' => 'nao',
            'tabela_preco' => 'nao',
            'segmento_atuacao' => 'Comercial',
            'endereco' => 'Rua das Flores, 100',
            'cep' => '01000-000',
            'bairro' => 'Centro',
            'municipio' => 'São Paulo',
            'estado' => 'SP',
            'entrega_diferente' => false,
            'telefone' => '(11) 3278-9011',
            'email' => 'compras@kntt.com.br',
        ], $extra);
    }

    #[Test]
    public function test_isento_dispensa_a_inscricao_e_grava_isento(): void
    {
        $this->actingAs($this->vendedor())
            ->post(route('cadastros.clientes.store'), $this->dados(['ie_isento' => true]))
            ->assertSessionHasNoErrors();

        $this->assertSame('ISENTO', ClienteParaCadastro::query()->sole()->inscricao_estadual);
    }

    #[Test]
    public function test_isento_ignora_o_que_estiver_digitado_no_campo(): void
    {
        $this->actingAs($this->vendedor())
            ->post(route('cadastros.clientes.store'), $this->dados(['ie_isento' => true, 'inscricao_estadual' => '123']))
            ->assertSessionHasNoErrors();

        $this->assertSame('ISENTO', ClienteParaCadastro::query()->sole()->inscricao_estadual);
    }

    #[Test]
    public function test_sem_a_flag_a_inscricao_continua_obrigatoria(): void
    {
        $this->actingAs($this->vendedor())
            ->post(route('cadastros.clientes.store'), $this->dados())
            ->assertSessionHasErrors('inscricao_estadual');

        $this->assertSame(0, ClienteParaCadastro::query()->count());
    }

    #[Test]
    public function test_inscricao_digitada_e_gravada_como_veio(): void
    {
        $this->actingAs($this->vendedor())
            ->post(route('cadastros.clientes.store'), $this->dados(['inscricao_estadual' => '110.042.490.114']))
            ->assertSessionHasNoErrors();

        $this->assertSame('110.042.490.114', ClienteParaCadastro::query()->sole()->inscricao_estadual);
    }
}
