<?php

namespace Tests\Feature;

use App\Models\Orcamento;
use App\Models\User;
use App\Models\VendedorPerfil;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tipo de venda por item do orçamento (2026-12-04), para o Portal receber o `invoiceType`
 * de cada produto. Qualquer mistura vale, menos consumo + revenda (o Portal recusa com 409).
 */
class OrcamentoTipoVendaPorItemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    /** @param  array<int, array<string, mixed>>  $itens */
    private function salvar(string $tipoVendaCabecalho, array $itens)
    {
        $u = User::factory()->create(['is_active' => true]);
        $u->assignRole('vendedor');
        VendedorPerfil::create(['user_id' => $u->id, 'cod_vendedor' => '010150']);

        return $this->actingAs($u)->post(route('orcamentos.store'), [
            'cliente_nome' => 'CENTRAL SUPERMERCADOS',
            'condicao_pagamento_codigo' => '067',
            'tipo_frete' => 'CIF',
            'tipo_venda' => $tipoVendaCabecalho,
            'tipo_produto_servico' => 'produto',
            'itens' => array_map(fn (array $i, int $n) => array_merge([
                'tipo_item' => 'bobina',
                'cod_produto' => "P{$n}",
                'descricao' => "ITEM {$n}",
                'quantidade' => 10,
                'valor_unitario' => 3,
                'calcula_ipi' => true,
            ], $i), $itens, array_keys($itens)),
        ]);
    }

    public function test_grava_o_tipo_do_item_e_vazio_fica_nulo_herdando_o_cabecalho(): void
    {
        $this->salvar('consumo', [[], ['tipo_venda' => 'servico'], ['tipo_venda' => '']])
            ->assertSessionHasNoErrors();

        $itens = Orcamento::first()->itens()->orderBy('id')->get();

        $this->assertSame([null, 'servico', null], $itens->pluck('tipo_venda')->all());
        $this->assertSame(['consumo', 'servico', 'consumo'], $itens->map->tipoVendaEfetivo()->all());
    }

    /** Serviço não tem IPI: o servidor desliga mesmo que o formulário mande ligado. */
    public function test_item_de_servico_nunca_leva_ipi(): void
    {
        $this->salvar('revenda', [[], ['tipo_venda' => 'servico', 'calcula_ipi' => true]])
            ->assertSessionHasNoErrors();

        $itens = Orcamento::first()->itens()->orderBy('id')->get();

        $this->assertSame([true, false], $itens->pluck('calcula_ipi')->all());
    }

    public function test_consumo_e_revenda_no_mesmo_orcamento_e_recusado_no_salvar(): void
    {
        $this->salvar('consumo', [[], ['tipo_venda' => 'revenda']])
            ->assertSessionHasErrors('itens');

        $this->assertSame(0, Orcamento::count());
    }

    /** O conflito conta o tipo HERDADO: o item vazio vale como revenda aqui. */
    public function test_conflito_conta_o_tipo_herdado(): void
    {
        $this->salvar('revenda', [['tipo_venda' => 'consumo'], []])
            ->assertSessionHasErrors('itens');
    }

    /**
     * O cabeçalho é só o padrão: se nenhum item o usa, ele não entra na conta (o pedido
     * no Portal leva os tipos dos itens, e consumo + serviço é aceito).
     */
    public function test_cabecalho_que_nenhum_item_usa_nao_gera_conflito(): void
    {
        $this->salvar('revenda', [['tipo_venda' => 'consumo'], ['tipo_venda' => 'servico']])
            ->assertSessionHasNoErrors();
    }

    public function test_revenda_com_servico_passa(): void
    {
        $this->salvar('revenda', [[], ['tipo_venda' => 'servico']])->assertSessionHasNoErrors();
        $this->assertSame(1, Orcamento::count());
    }
}
