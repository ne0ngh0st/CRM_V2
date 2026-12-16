<?php

namespace Tests\Feature;

use App\Models\Exportacao;
use App\Models\Pedido;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * /pedidos-emitidos: período de meses (De/Até) e filtro de faturamento, valendo igual
 * na tela e no Excel (2026-12-16).
 *
 * ⚠️ Um pedido por mês em 2025 (ano fechado, sem D-1) e valores todos diferentes, para
 * "um mês só" e "o período" não darem o mesmo número por acaso.
 */
class PedidosEmitidosPeriodoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        // jan (faturado), mar (aberto), jun (faturado), dez (aberto).
        foreach ([1 => true, 3 => false, 6 => true, 12 => false] as $mes => $faturado) {
            $data = Carbon::create(2025, $mes, 10);
            Pedido::create([
                'numero_pedido' => sprintf('P%02d', $mes),
                'cod_vendedor' => '000001',
                'data_pedido' => $data,
                'data_faturamento' => $faturado ? $data->copy()->addDays(2) : null,
                'valor_total' => $mes * 100,
                'status' => $faturado ? 'faturado' : 'pendente_totvs',
            ]);
        }
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        return $admin;
    }

    /** @return array{0: list<string>, 1: array, 2: array} [números, kpis, filtros] */
    private function emitidos(array $params): array
    {
        $saida = [];
        $this->actingAs($this->admin())
            ->get(route('pedidos.emitidos', ['ano' => 2025] + $params))
            ->assertOk()
            ->assertInertia(function ($page) use (&$saida) {
                $props = $page->toArray()['props'];
                $numeros = collect($props['pedidos']['data'])->pluck('numeroPedido')->sort()->values()->all();
                $saida = [$numeros, $props['kpis'], $props['filtros']];
            });

        return $saida;
    }

    public function test_periodo_traz_os_meses_entre_de_e_ate(): void
    {
        [$numeros, $kpis] = $this->emitidos(['mes_de' => 3, 'mes_ate' => 6]);

        $this->assertSame(['P03', 'P06'], $numeros);
        $this->assertEqualsWithDelta(900.0, $kpis['valorTotal'], 0.001);
    }

    public function test_ano_inteiro(): void
    {
        [$numeros] = $this->emitidos(['mes_de' => 1, 'mes_ate' => 12]);

        $this->assertSame(['P01', 'P03', 'P06', 'P12'], $numeros);
    }

    public function test_periodo_invertido_e_desvirado(): void
    {
        [$numeros, , $filtros] = $this->emitidos(['mes_de' => 6, 'mes_ate' => 3]);

        $this->assertSame(['P03', 'P06'], $numeros);
        $this->assertSame([3, 6], [$filtros['mes_de'], $filtros['mes_ate']]);
    }

    public function test_link_antigo_com_mes_continua_valendo(): void
    {
        [$numeros, , $filtros] = $this->emitidos(['mes' => 6]);

        $this->assertSame(['P06'], $numeros);
        $this->assertSame([6, 6], [$filtros['mes_de'], $filtros['mes_ate']]);
    }

    public function test_filtro_de_faturamento_no_periodo(): void
    {
        [$faturados, $kpis] = $this->emitidos(['mes_de' => 1, 'mes_ate' => 12, 'faturamento' => 'faturado']);
        $this->assertSame(['P01', 'P06'], $faturados);
        $this->assertSame(4, $kpis['total'], 'os tiles continuam contando o período inteiro');

        [$abertos] = $this->emitidos(['mes_de' => 1, 'mes_ate' => 12, 'faturamento' => 'aberto']);
        $this->assertSame(['P03', 'P12'], $abertos);
    }

    public function test_excel_acompanha_periodo_e_faturamento(): void
    {
        $this->actingAs($this->admin())
            ->post(route('pedidos.exportarEmitidos'), ['ano' => 2025, 'mes_de' => 1, 'mes_ate' => 12, 'faturamento' => 'aberto']);

        $exportacao = Exportacao::sole();
        $this->assertSame(Exportacao::STATUS_PRONTO, $exportacao->status, "Erro: {$exportacao->erro}");
        $this->assertSame(2, $exportacao->linhas);
        $this->assertStringContainsString('pedidos-emitidos-2025-1a12', $exportacao->nome_arquivo);
    }
}
