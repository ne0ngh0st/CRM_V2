<?php

namespace Tests\Feature;

use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use App\Services\Metas\MetaRankingResolver;
use App\Services\Pedidos\TipoOperacao;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EscreveRelatorio232;
use Tests\TestCase;

/**
 * 🥇 TES no 232 (2026-12-07): o relatório passou a trazer todas as saídas. Conta como venda
 * só item de TES de venda/serviço/entrega futura QUE gera financeiro (decisão do Tony,
 * 2026-12-08: bonificação, aparas e complementos não contam).
 *
 * Caso real que motivou: dezembro/2026 entrou com R$ 16,7 mi de transferência e remessa
 * somados a R$ 13,9 mi de venda — a venda do Painel dobrou.
 *
 * ⚠️ Valores todos diferentes entre si (300, 45, 1.000, 7, 20, 11): trocar "venda" por
 * "tudo" ou somar a categoria errada muda o número em qualquer combinação.
 */
class PedidosTipoOperacaoTest extends TestCase
{
    use EscreveRelatorio232;
    use RefreshDatabase;

    private const ABERTA = ['DT_FATURAMENTO' => '', 'NOTA_FISCAL' => '', 'SERIE' => '', 'TP_FAT' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        TipoOperacao::esquecerMapa();
        $this->prepararRelatorios();
    }

    protected function tearDown(): void
    {
        $this->removerRelatorios();
        TipoOperacao::esquecerMapa();

        parent::tearDown();
    }

    /** Pedido de venda com uma bonificação junto, um só de transferência e um de aparas. */
    private function importarCenario(): void
    {
        $this->escreverRelatorio232([
            ['PEDIDO' => '996001', 'COD_PROD' => 'A', 'VLR_TOTAL' => '300,00', 'TES' => '501', 'DESC_TES' => 'VENDAS', 'GERAFINANCEIRO' => 'S'],
            ['PEDIDO' => '996001', 'COD_PROD' => 'B', 'VLR_TOTAL' => '45,00', 'TES' => '565', 'DESC_TES' => 'BONIFICACAO', 'GERAFINANCEIRO' => 'N'],
            ['PEDIDO' => '996002', 'COD_PROD' => 'C', 'VLR_TOTAL' => '1.000,00', 'TES' => '641', 'DESC_TES' => 'TRANSFERENCIA PROD', 'GERAFINANCEIRO' => 'N'] + self::ABERTA,
            ['PEDIDO' => '996003', 'COD_PROD' => 'D', 'VLR_TOTAL' => '7,00', 'TES' => '607', 'DESC_TES' => 'OUTRA SAIDA', 'GERAFINANCEIRO' => 'S'],
        ]);

        $this->artisan('totvs:import-pedidos-emitidos')->assertSuccessful();
    }

    public function test_valor_total_do_pedido_e_so_a_venda(): void
    {
        $this->importarCenario();

        $misto = Pedido::where('numero_pedido', '996001')->firstOrFail();
        $this->assertEqualsWithDelta(300.0, (float) $misto->valor_total, 0.001, 'a bonificação não entra na venda');
        $this->assertEqualsWithDelta(45.0, (float) $misto->valor_outros, 0.001);
        $this->assertTrue($misto->conta_venda);

        $this->assertSame(
            ['A' => true, 'B' => false],
            PedidoItem::where('pedido_id', $misto->id)->orderBy('cod_produto')->pluck('conta_venda', 'cod_produto')->all()
        );
    }

    public function test_pedido_so_de_transferencia_entra_mas_nao_e_venda(): void
    {
        $this->importarCenario();

        $transf = Pedido::where('numero_pedido', '996002')->firstOrFail();
        $this->assertEqualsWithDelta(0.0, (float) $transf->valor_total, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $transf->valor_outros, 0.001);
        $this->assertFalse($transf->conta_venda);
    }

    /** Aparas gera financeiro (607 é "S") e mesmo assim não é venda. */
    public function test_aparas_com_financeiro_nao_conta_como_venda(): void
    {
        $this->importarCenario();

        $aparas = Pedido::where('numero_pedido', '996003')->firstOrFail();
        $this->assertFalse($aparas->conta_venda);
        $this->assertEqualsWithDelta(7.0, (float) $aparas->valor_outros, 0.001);
    }

    /** Valor E contagem das métricas: só o pedido de venda. */
    public function test_metricas_de_venda_contam_so_o_pedido_de_venda(): void
    {
        $this->importarCenario();

        $meta = app(MetaRankingResolver::class);
        $this->assertSame(1, $meta->pedidosTotal('2026-09-01', '2026-09-30'));
        $this->assertEqualsWithDelta(300.0, $meta->realizadoTotal('venda', '2026-09-01', '2026-09-30'), 0.001);
    }

    /** Caso da TES 989: não está no cadastro. Entra sem categoria e cai no GERAFINANCEIRO. */
    public function test_tes_desconhecida_entra_no_cadastro_e_segue_o_gerafinanceiro(): void
    {
        $this->escreverRelatorio232([
            ['PEDIDO' => '996010', 'VLR_TOTAL' => '20,00', 'TES' => '989', 'DESC_TES' => 'OUTRA SAIDA NOVA', 'GERAFINANCEIRO' => 'N'],
            ['PEDIDO' => '996011', 'VLR_TOTAL' => '11,00', 'TES' => '988', 'DESC_TES' => 'VENDA NOVA', 'GERAFINANCEIRO' => 'S'],
        ]);

        $this->artisan('totvs:import-pedidos-emitidos')
            ->expectsOutputToContain('TES sem categoria')
            ->assertSuccessful();

        $this->assertSame('OUTRA SAIDA NOVA', DB::table('tes')->where('codigo', '989')->value('texto_padrao'));
        $this->assertNull(DB::table('tes')->where('codigo', '989')->value('categoria'));
        $this->assertFalse(Pedido::where('numero_pedido', '996010')->value('conta_venda'));
        $this->assertTrue(Pedido::where('numero_pedido', '996011')->value('conta_venda'));
    }

    /** Arquivo de 32 colunas (antes de 2026-12-07): tudo era venda, e continua sendo. */
    public function test_arquivo_sem_tes_continua_contando_como_venda(): void
    {
        $this->escreverRelatorio232([['PEDIDO' => '996020', 'VLR_TOTAL' => '20,00']]);

        $this->artisan('totvs:import-pedidos-emitidos')->assertSuccessful();

        $pedido = Pedido::where('numero_pedido', '996020')->firstOrFail();
        $this->assertTrue($pedido->conta_venda);
        $this->assertEqualsWithDelta(20.0, (float) $pedido->valor_total, 0.001);
    }

    public function test_tela_de_emitidos_mostra_so_venda_por_padrao(): void
    {
        $this->importarCenario();

        [$numeros, $kpis] = $this->emitidos([]);

        $this->assertSame(['996001'], $numeros);
        $this->assertEqualsWithDelta(300.0, $kpis['valorTotal'], 0.001, 'o mesmo número do Painel');
        $this->assertSame(1, $kpis['total']);
    }

    /** Filtro por categoria: o valor é o dos ITENS daquela categoria, não o do pedido. */
    public function test_filtro_de_bonificacao_traz_o_pedido_misto_com_o_valor_da_bonificacao(): void
    {
        $this->importarCenario();

        [$numeros, $kpis] = $this->emitidos(['operacao' => 'bonificacao']);

        $this->assertSame(['996001'], $numeros);
        $this->assertEqualsWithDelta(45.0, $kpis['valorTotal'], 0.001);
    }

    public function test_filtro_de_transferencia_e_todas(): void
    {
        $this->importarCenario();

        [$numeros, $kpis] = $this->emitidos(['operacao' => 'transferencia']);
        $this->assertSame(['996002'], $numeros);
        $this->assertEqualsWithDelta(1000.0, $kpis['valorTotal'], 0.001);

        [$numeros, $kpis] = $this->emitidos(['operacao' => 'todas']);
        $this->assertSame(['996001', '996002', '996003'], $numeros);
        $this->assertEqualsWithDelta(1352.0, $kpis['valorTotal'], 0.001);
    }

    /** Valor desconhecido na URL não pode virar "tela vazia" — cai no padrão. */
    public function test_operacao_desconhecida_cai_no_padrao(): void
    {
        $this->importarCenario();

        [$numeros] = $this->emitidos(['operacao' => 'nao-existe']);

        $this->assertSame(['996001'], $numeros);
    }

    public function test_payload_traz_operacao_do_pedido_e_dos_itens(): void
    {
        $this->importarCenario();

        $pedidos = [];
        $this->actingAs($this->admin())
            ->get(route('pedidos.emitidos', ['ano' => 2026, 'mes' => 9, 'operacao' => 'todas']))
            ->assertInertia(function ($page) use (&$pedidos) {
                $pedidos = collect($page->toArray()['props']['pedidos']['data'])->keyBy('numeroPedido');
            });

        $this->assertSame(['Bonificação / amostra'], $pedidos['996001']['operacoes']);
        $this->assertEqualsWithDelta(300.0, $pedidos['996001']['valorTotal'], 0.001);
        $this->assertEqualsWithDelta(1000.0, $pedidos['996002']['valorTotal'], 0.001, 'remessa mostra o valor dela, não R$ 0');
        $this->assertSame('Outras saídas', collect($pedidos['996003']['itens'])->first()['operacao']);
        $this->assertSame('VENDA DE APARAS', collect($pedidos['996003']['itens'])->first()['operacaoDescricao']);
    }

    #[DataProvider('casosDeCfop')]
    public function test_categoria_deduzida_do_cfop(string $cfop, string $finalidade, string $esperada): void
    {
        $this->assertSame($esperada, TipoOperacao::deduzir($cfop, $finalidade));
    }

    /** @return array<string, array{string, string, string}> */
    public static function casosDeCfop(): array
    {
        return [
            'venda dentro do estado' => ['5101', 'VENDA PRODUTO C ICMS', 'venda'],
            'venda interestadual' => ['6102', 'VENDA COM C/ICMS', 'venda'],
            'serviço' => ['5933', 'PRESTACAO DE SERVICO', 'servico'],
            'bonificação' => ['5910', 'BONIFICACAO S/ IPI', 'bonificacao'],
            'amostra grátis' => ['5911', 'AMOSTRA GRATIS', 'bonificacao'],
            'transferência' => ['5151', 'TRANSFERENCIA ENTRE FILIAIS', 'transferencia'],
            'faturamento de entrega futura' => ['5922', 'SIMPLES FATURAMENTO', 'entrega_futura'],
            'remessa de entrega futura' => ['5116', 'REMESSA P/ENTREGA FUTURA', 'remessa'],
            'complemento com CFOP de venda' => ['5101', 'COMPLEMENTO DE ICMS', 'complemento'],
            'aparas com CFOP de outras' => ['5949', 'VENDA DE APARAS', 'outras'],
            'devolução de compra' => ['5202', 'DEVOLUCAO COM ICMS', 'devolucao'],
            'simples remessa' => ['5949', 'SIMPLES REMESSA', 'remessa'],
        ];
    }

    /** O cadastro versionado classifica todas as 169 TES de saída. */
    public function test_cadastro_versionado_nao_tem_tes_sem_categoria(): void
    {
        $this->assertSame(169, DB::table('tes')->count());
        $this->assertSame(0, DB::table('tes')->whereNull('categoria')->count());
        $this->assertSame('bonificacao', DB::table('tes')->where('codigo', '565')->value('categoria'));
        $this->assertSame('complemento', DB::table('tes')->where('codigo', '547')->value('categoria'));
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private function emitidos(array $filtros): array
    {
        $numeros = [];
        $kpis = [];

        $this->actingAs($this->admin())
            ->get(route('pedidos.emitidos', ['ano' => 2026, 'mes' => 9] + $filtros))
            ->assertOk()
            ->assertInertia(function ($page) use (&$numeros, &$kpis) {
                $props = $page->toArray()['props'];
                $numeros = collect($props['pedidos']['data'])->pluck('numeroPedido')->sort()->values()->all();
                $kpis = $props['kpis'];
            });

        return [$numeros, $kpis];
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('admin');

        return $admin;
    }
}
