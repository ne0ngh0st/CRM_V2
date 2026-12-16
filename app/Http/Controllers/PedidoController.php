<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ExportaPlanilha;
use App\Models\User;
use App\Models\Pedido;
use App\Services\Dashboard\DashboardScopeResolver;
use App\Services\Metas\MetaRankingResolver;
use App\Services\Pedidos\StatusPedidoResolver;
use App\Services\Pedidos\TipoOperacao;
use App\Services\Vendedores\NomeVendedorResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class PedidoController extends Controller
{
    use ExportaPlanilha;

    public function __construct(
        private readonly DashboardScopeResolver $scopeResolver,
        private readonly MetaRankingResolver $metaRanking,
        private readonly StatusPedidoResolver $statusPedido,
        private readonly NomeVendedorResolver $nomeVendedor,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $role = $user->getRoleNames()->first();

        $scope = $this->scopeResolver->resolveDaRequest($user, $request);

        $hoje = now()->toDateString();
        $em7Dias = now()->addDays(7)->toDateString();

        $busca = trim((string) $request->string('busca'));
        $status = (string) $request->string('status');
        $dataInicio = (string) $request->string('data_inicio');
        $dataFim = (string) $request->string('data_fim');
        $situacao = (string) $request->string('situacao') ?: 'todos';
        $ordenar = (string) $request->string('ordenar') ?: 'previsao_asc';
        $operacao = TipoOperacao::doFiltro((string) $request->string('operacao'));

        $kpis = $this->kpisAbertos($request, $hoje, $em7Dias);

        $pedidos = $this->listaQueryAbertos($request)
            ->with(['cliente:id,razao_social,cnpj,telefone,email', 'itens'])
            ->paginate(20)
            ->withQueryString();

        $nomesPorCodVendedor = $this->nomeVendedor->porCodigo($pedidos->getCollection()->pluck('cod_vendedor'));

        $pedidos->through(fn (Pedido $p) => [
            'id' => $p->id,
            'numeroPedido' => $p->numero_pedido,
            'cliente' => $p->cliente ? [
                'id' => $p->cliente->id,
                'razaoSocial' => $p->cliente->razao_social,
                'cnpj' => $p->cliente->cnpj,
                'telefone' => $p->cliente->telefone,
                'email' => $p->cliente->email,
            ] : null,
            'codVendedor' => $p->cod_vendedor,
            'vendedorNome' => $nomesPorCodVendedor[$p->cod_vendedor] ?? $p->cod_vendedor,
            'dataPedido' => optional($p->data_pedido)->format('d/m/Y'),
            'dataPrevisaoFaturamento' => optional($p->data_previsao_faturamento)->format('d/m/Y'),
            'dataEntregaPrevista' => optional($p->data_entrega_prevista)->format('d/m/Y'),
            'dataPcp' => optional($p->data_pcp)->format('d/m/Y'),
            'carga' => $p->carga,
            'condicaoPagamento' => $p->condicao_pagamento,
            'situacao' => $this->classificarSituacao($p->data_previsao_faturamento, $hoje, $em7Dias),
            'diasAtraso' => $p->data_previsao_faturamento && $p->data_previsao_faturamento->toDateString() < $hoje
                ? (int) $p->data_previsao_faturamento->diffInDays(now())
                : null,
            'valorTotal' => $p->valorExibido(),
            ...TipoOperacao::doPedido($p),
            ...$this->statusPedido->paraTela($p),
            'itens' => $p->itens->map(fn ($item) => [
                'codProduto' => $item->cod_produto,
                'descricao' => $item->descricao,
                'quantidade' => (float) $item->quantidade,
                'quantidadeLiberada' => $item->quantidade_liberada !== null ? (float) $item->quantidade_liberada : null,
                'valorUnitario' => (float) $item->valor_unitario,
                'valorTotal' => (float) $item->valor_total,
                ...TipoOperacao::doItem($item),
            ])->values(),
        ]);

        return Inertia::render('Pedidos/Index', [
            'role' => $role,
            'pedidos' => $pedidos,
            'kpis' => $kpis,
            'filtros' => [
                'busca' => $busca,
                'situacao' => $situacao,
                'status' => $status,
                'data_inicio' => $dataInicio,
                'data_fim' => $dataFim,
                'ordenar' => $ordenar,
                'operacao' => $operacao,
            ],
            'opcoes' => [
                'operacoes' => TipoOperacao::opcoesDoFiltro(),
                /*
                 * ⚠️ Só os status que um pedido EM ABERTO pode ter, e cada um com o
                 * rótulo já resolvido no servidor.
                 *
                 * A versão anterior mandava os 6 valores do enum e 5 deles devolviam
                 * tela vazia: `faturado` é excluído pelo `whereNull('data_faturamento')`
                 * da query, e `separacao`/`bloqueio`/`wms`/`liberado` nunca foram
                 * escritos por import nenhum — só pelo seeder. Filtro que devolve vazio
                 * é pior que filtro ausente, porque parece defeito da busca.
                 */
                'status' => array_map(
                    fn (string $valor) => ['valor' => $valor, 'rotulo' => $this->statusPedido->rotulo($valor)],
                    StatusPedidoResolver::statusEmAberto()
                ),
            ],
            'visao' => $this->scopeResolver->visaoParaTela($user, $scope),
        ]);
    }

    public function exportarAbertos(Request $request): RedirectResponse
    {
        return $this->entregarPlanilha('pedidos-abertos', $request);
    }

    /**
     * Os 5 KPIs do topo de /pedidos-abertos, numa VARREDURA SÓ.
     *
     * ⚠️ Eram quatro chamadas a `baseQueryAbertos()` — quatro varreduras da mesma faixa de
     * pedidos e quatro resoluções de escopo (cada `baseQueryAbertos()` chama o
     * `DashboardScopeResolver`, que consulta roles/perfis). Agregar por `SUM(condição)` na
     * mesma passada responde tudo de uma vez, e foi o que deixou o "Valor em aberto"
     * entrar de graça — mesmo padrão de `DashboardBlocos::pedidosEmitidos()`.
     *
     * ⚠️ `SUM(cond)` dá o mesmo número que o `COUNT` que ele substitui: previsão nula torna
     * a comparação NULL, e o SUM ignora NULL exatamente como o WHERE ignorava a linha.
     *
     * @return array{totalAberto: int, valorEmAberto: float, atrasados: int, vencendo: int, valorEmRisco: float}
     */
    private function kpisAbertos(Request $request, string $hoje, string $em7Dias): array
    {
        $emRisco = '(data_previsao_faturamento < ? OR data_previsao_faturamento BETWEEN ? AND ?)';
        $valor = self::expressaoDeValor(TipoOperacao::doFiltro((string) $request->string('operacao')));

        $linha = $this->baseQueryAbertos($request)
            ->selectRaw('COUNT(*) as total_aberto')
            ->selectRaw("COALESCE(SUM({$valor}), 0) as valor_em_aberto")
            ->selectRaw('COALESCE(SUM(data_previsao_faturamento < ?), 0) as atrasados', [$hoje])
            ->selectRaw('COALESCE(SUM(data_previsao_faturamento BETWEEN ? AND ?), 0) as vencendo', [$hoje, $em7Dias])
            ->selectRaw("COALESCE(SUM(CASE WHEN {$emRisco} THEN {$valor} END), 0) as valor_em_risco", [$hoje, $hoje, $em7Dias])
            ->first();

        return [
            'totalAberto' => (int) ($linha->total_aberto ?? 0),
            'valorEmAberto' => (float) ($linha->valor_em_aberto ?? 0),
            'atrasados' => (int) ($linha->atrasados ?? 0),
            'vencendo' => (int) ($linha->vencendo ?? 0),
            'valorEmRisco' => (float) ($linha->valor_em_risco ?? 0),
        ];
    }

    /** Escopo (cod_vendedor) + busca/status/data. Pedidos em aberto que estão no último 200 (Pedido::naCarteiraAberta). Usado por index() (KPIs e lista) e exportarAbertos(). */
    protected function baseQueryAbertos(Request $request): Builder
    {
        $scope = $this->scopeResolver->resolveDaRequest($request->user(), $request);

        $busca = trim((string) $request->string('busca'));
        $status = (string) $request->string('status');
        $dataInicio = (string) $request->string('data_inicio');
        $dataFim = (string) $request->string('data_fim');

        $query = Pedido::query()->naCarteiraAberta()
            ->daOperacao(TipoOperacao::doFiltro((string) $request->string('operacao')));

        if ($scope['codVendedores'] !== null) {
            $query->whereIn('cod_vendedor', $scope['codVendedores']);
        }

        if ($busca !== '') {
            $query->where(function ($q) use ($busca) {
                $q->where('numero_pedido', 'like', "%{$busca}%")
                    ->orWhereHas('cliente', fn ($c) => $c->where('razao_social', 'like', "%{$busca}%")->orWhere('cnpj', 'like', "%{$busca}%"))
                    ->orWhereHas('itens', fn ($i) => $i->where('descricao', 'like', "%{$busca}%")->orWhere('cod_produto', 'like', "%{$busca}%"));
            });
        }

        /*
         * ⚠️ Whitelist, não decoração. O valor vem da query string e, sem a checagem,
         * um status que não existe mais (um link salvo com `?status=wms`, por exemplo)
         * devolve a tela vazia como se a carteira não tivesse pedido nenhum. Ignorar o
         * filtro desconhecido mostra a lista completa, que é o comportamento honesto.
         */
        if ($status !== '' && in_array($status, StatusPedidoResolver::todos(), true)) {
            $query->where('status', $status);
        }

        if ($dataInicio !== '') {
            $query->where('data_pedido', '>=', $dataInicio);
        }

        if ($dataFim !== '') {
            $query->where('data_pedido', '<=', $dataFim);
        }

        return $query;
    }

    /** baseQueryAbertos() + situação + ordenação. Usado por index() (lista) e pelo CatalogoDeExportacoes. */
    /**
     * ⚠️ Público porque o CatalogoDeExportacoes monta a mesma query em dois contextos: a
     * requisição e o job de exportação. Uma segunda cópia divergiria da tela no dia em
     * que um filtro novo entrasse aqui (Regra de ouro nº 8).
     */
    public function listaQueryAbertos(Request $request): Builder
    {
        $query = $this->baseQueryAbertos($request);
        $hoje = now()->toDateString();
        $em7Dias = now()->addDays(7)->toDateString();
        $situacao = (string) $request->string('situacao') ?: 'todos';
        $ordenar = (string) $request->string('ordenar') ?: 'previsao_asc';

        match ($situacao) {
            'atrasado' => $query->where('data_previsao_faturamento', '<', $hoje),
            'vencendo' => $query->whereBetween('data_previsao_faturamento', [$hoje, $em7Dias]),
            'risco' => $query->where(fn ($q) => $q->where('data_previsao_faturamento', '<', $hoje)
                ->orWhereBetween('data_previsao_faturamento', [$hoje, $em7Dias])),
            'no_prazo' => $query->where(fn ($q) => $q->where('data_previsao_faturamento', '>', $em7Dias)->orWhereNull('data_previsao_faturamento')),
            default => null,
        };

        /*
         * ⚠️ SEM `data_previsao_faturamento IS NULL` na frente.
         *
         * Expressão como primeira chave de ordenação impede o uso do índice — medido
         * aqui: 6,6 ms com a expressão contra 0,73 ms sem ela, 9x. É o mesmo anti-padrão
         * que a Carteira já tinha corrigido em agosto e que sobreviveu nesta tela.
         *
         * A expressão existia para jogar os pedidos sem previsão para o fim. Ela não faz
         * falta: medido em 2026-08-27, ZERO dos 3.517 pedidos em aberto têm previsão nula
         * (o TOTVS sempre preenche). Se um dia passarem a existir, no ASC eles apareceriam
         * primeiro — e aí a decisão precisa ser tomada de novo, com o número na mão.
         */
        match ($ordenar) {
            'previsao_desc' => $query->orderByDesc('data_previsao_faturamento'),
            'valor_desc' => $query->orderByDesc('valor_total'),
            'valor_asc' => $query->orderBy('valor_total'),
            'data_pedido_desc' => $query->orderByDesc('data_pedido'),
            'data_pedido_asc' => $query->orderBy('data_pedido'),
            default => $query->orderBy('data_previsao_faturamento'),
        };

        return $query;
    }

    /**
     * Pedidos emitidos = toda a tabela `pedidos` (ex-META_VENDA do legado).
     * Período mensal com a mesma janela D-1 da Home / Metas.
     */
    public function emitidos(Request $request): Response
    {
        $user = $request->user();
        $role = $user->getRoleNames()->first();

        $scope = $this->scopeResolver->resolveDaRequest($user, $request);
        $codVendedores = $scope['codVendedores'];

        [$ano, $mesDe, $mesAte] = self::periodoDeEmitidos($request);
        $busca = trim((string) $request->string('busca'));
        $faturamento = (string) $request->string('faturamento'); // '' | faturado | aberto
        if (! in_array($faturamento, ['faturado', 'aberto'], true)) {
            $faturamento = '';
        }
        $ordenar = (string) $request->string('ordenar') ?: 'data_pedido_desc';
        $operacao = TipoOperacao::doFiltro((string) $request->string('operacao'));

        [$inicio, $fim] = $this->metaRanking->intervaloDatas($ano, $mesDe, $mesAte);

        // KPIs no período (sem filtro faturamento da listagem — chips continuam corretos).
        // A operação ENTRA: com o padrão "venda", o valor é o mesmo do Painel e do /metas.
        $kpiBase = Pedido::query()->whereBetween('data_pedido', [$inicio, $fim])->daOperacao($operacao);
        if ($codVendedores !== null) {
            $kpiBase->whereIn('cod_vendedor', $codVendedores);
        }
        if ($busca !== '') {
            $kpiBase->where(function ($q) use ($busca) {
                $q->where('numero_pedido', 'like', "%{$busca}%")
                    ->orWhereHas('cliente', fn ($c) => $c->where('razao_social', 'like', "%{$busca}%")->orWhere('cnpj', 'like', "%{$busca}%"));
            });
        }

        $kpis = [
            'total' => (clone $kpiBase)->count(),
            'valorTotal' => $this->valorDaOperacao($kpiBase, $operacao),
            'faturados' => (clone $kpiBase)->whereNotNull('data_faturamento')->count(),
            'emAberto' => (clone $kpiBase)->emAberto()->count(),
        ];

        $pedidos = $this->listaQueryEmitidos($request)
            ->with(['cliente:id,razao_social,cnpj,telefone,email', 'itens'])
            ->paginate(25)
            ->withQueryString();

        $nomesPorCodVendedor = $this->nomeVendedor->porCodigo($pedidos->getCollection()->pluck('cod_vendedor'));

        $pedidos->through(fn (Pedido $p) => [
            'id' => $p->id,
            'numeroPedido' => $p->numero_pedido,
            'cliente' => $p->cliente ? [
                'id' => $p->cliente->id,
                'razaoSocial' => $p->cliente->razao_social,
                'cnpj' => $p->cliente->cnpj,
                'telefone' => $p->cliente->telefone,
                'email' => $p->cliente->email,
            ] : null,
            'codVendedor' => $p->cod_vendedor,
            'vendedorNome' => $nomesPorCodVendedor[$p->cod_vendedor] ?? $p->cod_vendedor,
            'dataPedido' => optional($p->data_pedido)->format('d/m/Y'),
            'dataFaturamento' => optional($p->data_faturamento)->format('d/m/Y'),
            'dataPrevisaoFaturamento' => optional($p->data_previsao_faturamento)->format('d/m/Y'),
            'dataEntregaPrevista' => optional($p->data_entrega_prevista)->format('d/m/Y'),
            'dataPcp' => optional($p->data_pcp)->format('d/m/Y'),
            'carga' => $p->carga,
            'condicaoPagamento' => $p->condicao_pagamento,
            'faturado' => $p->data_faturamento !== null,
            'valorTotal' => $p->valorExibido(),
            ...TipoOperacao::doPedido($p),
            'itens' => $p->itens->map(fn ($item) => [
                'codProduto' => $item->cod_produto,
                'descricao' => $item->descricao,
                'quantidade' => (float) $item->quantidade,
                'quantidadeLiberada' => $item->quantidade_liberada !== null ? (float) $item->quantidade_liberada : null,
                'valorUnitario' => (float) $item->valor_unitario,
                'valorTotal' => (float) $item->valor_total,
                ...TipoOperacao::doItem($item),
            ])->values(),
        ]);

        return Inertia::render('Pedidos/Emitidos', [
            'role' => $role,
            'pedidos' => $pedidos,
            'kpis' => $kpis,
            'periodo' => [
                'inicio' => $inicio,
                'fim' => $fim,
                'd1' => $ano === (int) now()->year && $mesAte === (int) now()->month,
            ],
            'filtros' => [
                'ano' => $ano,
                'mes_de' => $mesDe,
                'mes_ate' => $mesAte,
                'busca' => $busca,
                'faturamento' => $faturamento,
                'ordenar' => $ordenar,
                'operacao' => $operacao,
            ],
            'opcoes' => [
                'anos' => range((int) now()->year, (int) now()->year - 2),
                'operacoes' => TipoOperacao::opcoesDoFiltro(),
            ],
            'visao' => $this->scopeResolver->visaoParaTela($user, $scope),
        ]);
    }

    public function exportarEmitidos(Request $request): RedirectResponse
    {
        return $this->entregarPlanilha('pedidos-emitidos', $request);
    }

    /**
     * Período de /pedidos-emitidos: ano + mês inicial e final (`mes_de`/`mes_ate`).
     *
     * Um lugar só porque três pontos precisam da MESMA resposta: a tela, a query da
     * listagem/Excel e o nome do arquivo no CatalogoDeExportacoes (Regra de ouro nº 8).
     * `mes` (o parâmetro antigo, um mês só) continua valendo para link salvo.
     * Período invertido (dez → jan) é desvirado em vez de devolver lista vazia.
     *
     * @return array{0: int, 1: int, 2: int} [ano, mesDe, mesAte]
     */
    public static function periodoDeEmitidos(Request $request): array
    {
        $ano = (int) ($request->integer('ano') ?: now()->year);
        $mesUnico = (int) ($request->integer('mes') ?: now()->month);
        $mesDe = max(1, min(12, (int) ($request->integer('mes_de') ?: $mesUnico)));
        $mesAte = max(1, min(12, (int) ($request->integer('mes_ate') ?: $mesUnico)));

        if ($mesDe > $mesAte) {
            [$mesDe, $mesAte] = [$mesAte, $mesDe];
        }

        return [$ano, $mesDe, $mesAte];
    }

    /** Escopo (cod_vendedor) + período (ano, mês de/até) + busca/faturamento. Usado por emitidos() (lista) e exportarEmitidos(). */
    protected function baseQueryEmitidos(Request $request): Builder
    {
        $scope = $this->scopeResolver->resolveDaRequest($request->user(), $request);

        [$ano, $mesDe, $mesAte] = self::periodoDeEmitidos($request);
        $busca = trim((string) $request->string('busca'));
        $faturamento = (string) $request->string('faturamento');
        if (! in_array($faturamento, ['faturado', 'aberto'], true)) {
            $faturamento = '';
        }

        [$inicio, $fim] = $this->metaRanking->intervaloDatas($ano, $mesDe, $mesAte);

        $query = Pedido::query()->whereBetween('data_pedido', [$inicio, $fim])
            ->daOperacao(TipoOperacao::doFiltro((string) $request->string('operacao')));

        if ($scope['codVendedores'] !== null) {
            $query->whereIn('cod_vendedor', $scope['codVendedores']);
        }

        if ($busca !== '') {
            $query->where(function ($q) use ($busca) {
                $q->where('numero_pedido', 'like', "%{$busca}%")
                    ->orWhereHas('cliente', fn ($c) => $c->where('razao_social', 'like', "%{$busca}%")->orWhere('cnpj', 'like', "%{$busca}%"))
                    ->orWhereHas('itens', fn ($i) => $i->where('descricao', 'like', "%{$busca}%")->orWhere('cod_produto', 'like', "%{$busca}%"));
            });
        }

        match ($faturamento) {
            'faturado' => $query->whereNotNull('data_faturamento'),
            'aberto' => $query->emAberto(),
            default => null,
        };

        return $query;
    }

    /** baseQueryEmitidos() + ordenação. Usado por emitidos() (lista) e pelo CatalogoDeExportacoes. */
    /**
     * ⚠️ Público porque o CatalogoDeExportacoes monta a mesma query em dois contextos: a
     * requisição e o job de exportação. Uma segunda cópia divergiria da tela no dia em
     * que um filtro novo entrasse aqui (Regra de ouro nº 8).
     */
    public function listaQueryEmitidos(Request $request): Builder
    {
        $query = $this->baseQueryEmitidos($request);
        $ordenar = (string) $request->string('ordenar') ?: 'data_pedido_desc';

        match ($ordenar) {
            'valor_desc' => $query->orderByDesc('valor_total'),
            'valor_asc' => $query->orderBy('valor_total'),
            'data_pedido_asc' => $query->orderBy('data_pedido'),
            'faturamento_desc' => $query->orderByRaw('data_faturamento IS NULL, data_faturamento DESC'),
            'faturamento_asc' => $query->orderByRaw('data_faturamento IS NULL, data_faturamento ASC'),
            default => $query->orderByDesc('data_pedido'),
        };

        return $query;
    }

    /**
     * O valor somado nos KPIs, coerente com o filtro "Operação":
     *   - venda: só a venda (`valor_total`) — o mesmo número do Painel e do /metas;
     *   - todas: venda + outras operações;
     *   - uma categoria: só os ITENS daquela categoria (o pedido de venda que leva uma
     *     bonificação junto entra no filtro "Bonificação" com o valor da bonificação).
     */
    private function valorDaOperacao(Builder $base, string $operacao): float
    {
        if ($operacao === TipoOperacao::PADRAO || $operacao === TipoOperacao::TODAS) {
            return (float) (clone $base)->selectRaw('COALESCE(SUM('.self::expressaoDeValor($operacao).'), 0) as v')->value('v');
        }

        $itens = \Illuminate\Support\Facades\DB::table('pedido_itens as pi')
            ->leftJoin('tes as t', 't.codigo', '=', 'pi.tes')
            ->whereIn('pi.pedido_id', (clone $base)->select('pedidos.id'));

        $operacao === TipoOperacao::NAO_CLASSIFICADA
            ? $itens->whereNotNull('pi.tes')->whereNull('t.categoria')
            : $itens->where('t.categoria', $operacao);

        return (float) $itens->sum('pi.valor_total');
    }

    /**
     * Coluna de valor de pedido para a operação (no nível do pedido, sem descer ao item).
     * ⚠️ Em /pedidos-abertos o filtro por categoria usa venda + outros do pedido inteiro:
     * aproximação aceita ali (o KPI é carteira, e pedido misto é minoria — 356 de 3.324
     * em dez/2026); em /pedidos-emitidos o KPI desce ao item ({@see valorDaOperacao()}).
     */
    private static function expressaoDeValor(string $operacao): string
    {
        return $operacao === TipoOperacao::PADRAO ? 'valor_total' : '(valor_total + valor_outros)';
    }

    private function classificarSituacao(?Carbon $previsao, string $hoje, string $em7Dias): string
    {
        if (! $previsao) {
            return 'sem_previsao';
        }

        $data = $previsao->toDateString();

        return match (true) {
            $data < $hoje => 'atrasado',
            $data <= $em7Dias => 'vencendo',
            default => 'no_prazo',
        };
    }
}
