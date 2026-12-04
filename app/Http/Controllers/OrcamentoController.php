<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ExportaPlanilha;
use App\Jobs\EnviarPedidoAoPortalJob;
use App\Models\Cliente;
use App\Models\EtiquetaMateriaPrima;
use App\Models\Lead;
use App\Models\Orcamento;
use App\Models\OrcamentoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Dashboard\DashboardScopeResolver;
use App\Services\Notificacao\NotificacaoService;
use App\Services\Orcamento\NivelAprovacaoCalculator;
use App\Services\Orcamento\OrcamentoCalculoService;
use App\Services\Orcamento\CondicoesPagamento;
use App\Services\Portal\GeradorDePedidoNoPortal;
use App\Services\Portal\PortalPedidoInvalidoException;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class OrcamentoController extends Controller
{
    use ExportaPlanilha;

    private const ORDEM_NIVEL = ['nenhum' => 0, 'supervisor' => 1, 'diretor' => 2];

    private const OUTRAS_INFORMACOES_PADRAO = [
        'variacao_producao_personalizado' => '(+ ou - 10% da quantidade produzida)',
        'prazo_producao' => '10 dias após a aprovação do LAYOUT',
        'garantia_imagem' => '5 anos',
        'texto_importante' => 'Os preços deste orçamento têm validade de 5 dias a partir da data de emissão.',
    ];

    /**
     * Diretor e supervisor entram em Orçamentos na FILA, não na base inteira.
     *
     * Sem isto o diretor via os ~1.800 orçamentos da empresa e tinha que achar os
     * poucos que pedem a decisão dele — e no celular o cartão ainda escondia o
     * desconto até expandir. Pedido do Tony em 2026-09-17.
     *
     * ⚠️ `ver=todos` é o escape: o tile "Total" e o card do Painel apontam pra ele.
     * Sem o sentinela, "Limpar filtros" e o próprio Total cairiam de novo na fila,
     * e o número do tile não bateria com a lista (o caso que o Tony recusou na
     * Carteira em 2026-09-15).
     *
     * ⚠️ Admin NÃO tem fila: o trabalho dele não é aprovar, é ver tudo.
     */
    private const FILA_POR_PERFIL = [
        'diretor' => ['status' => 'pendente', 'nivel' => 'diretor'],
        'supervisor' => ['status' => 'pendente', 'nivel' => 'supervisor'],
    ];

    public function __construct(
        private readonly DashboardScopeResolver $scopeResolver,
        private readonly NivelAprovacaoCalculator $calculator,
        private readonly OrcamentoCalculoService $calculoService,
        private readonly NotificacaoService $notificacaoService,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $role = $user->getRoleNames()->first();

        if ($destino = $this->redirecionarParaFila($request, $role)) {
            return $destino;
        }

        $scope = $this->scopeResolver->resolveDaRequest($user, $request);

        $busca = trim((string) $request->string('busca'));
        $status = (string) $request->string('status');
        $nivel = (string) $request->string('nivel');
        $dataInicio = (string) $request->string('data_inicio');
        $dataFim = (string) $request->string('data_fim');

        $portalHabilitado = (bool) config('portal.habilitado');

        $listaQuery = fn () => $this->baseQuery($request);
        $kpisQuery = fn () => $this->baseQuery($request, comFacetas: false);

        $kpis = $this->kpis($kpisQuery());

        $orcamentos = $listaQuery()
            ->with(['user:id,name,display_name', 'aprovadoPor:id,name,display_name', 'respostaClientePor:id,name,display_name', 'cliente:id,cod_cliente,loja', 'itens'])
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $orcamentos->through(fn (Orcamento $o) => [
            'id' => $o->id,
            'clienteNome' => $o->cliente_nome,
            'clienteCnpj' => $o->cliente_cnpj,
            'codigoTotvs' => $o->cliente?->codigoTotvs(),
            'clienteContato' => $o->cliente_contato,
            'vendedorNome' => $o->user->display_name ?: $o->user->name,
            'formaPagamento' => $o->forma_pagamento,
            'tipoFrete' => $o->tipo_frete,
            'tipoVenda' => $o->tipo_venda,
            'condicaoPagamentoCodigo' => $o->condicao_pagamento_codigo,
            // Só quando o modal vai precisar: reconhecer o texto custa uma passada na lista.
            'condicaoPagamentoSugerida' => $portalHabilitado && $o->condicao_pagamento_codigo === null
                ? CondicoesPagamento::sugerirCodigo($o->forma_pagamento)
                : null,
            'tipoProdutoServico' => $o->tipo_produto_servico,
            'valorTotal' => (float) $o->valor_total,
            'dataValidade' => optional($o->data_validade)->format('Y-m-d'),
            'dataValidadeFormatada' => optional($o->data_validade)->format('d/m/Y'),
            'validadeSituacao' => $this->classificarValidade($o->data_validade),
            'descontoPctMax' => (float) $o->desconto_pct_max,
            'nivelAprovacao' => $o->nivel_aprovacao,
            'statusGestor' => $o->status_gestor,
            'aprovadoPorNome' => $o->aprovadoPor ? ($o->aprovadoPor->display_name ?: $o->aprovadoPor->name) : null,
            'aprovadoEm' => optional($o->aprovado_em)->format('d/m/Y H:i'),
            'motivoRejeicao' => $o->motivo_rejeicao,
            'respostaCliente' => $o->resposta_cliente,
            'respostaClienteRotulo' => $o->rotuloRespostaCliente(),
            'motivoRecusaCliente' => $o->motivo_recusa_cliente,
            'motivoRecusaClienteTexto' => $o->motivo_recusa_cliente_texto,
            'respostaClientePorNome' => $o->respostaClientePor ? ($o->respostaClientePor->display_name ?: $o->respostaClientePor->name) : null,
            'respostaClienteEm' => optional($o->resposta_cliente_em)->format('d/m/Y H:i'),
            'podeRegistrarRespostaCliente' => ! $o->foiEnviadoAoPortal() && $this->podeRegistrarRespostaCliente($user, $o),
            'criadoEm' => $o->created_at->format('d/m/Y'),
            'podeDecidir' => $o->status_gestor === 'pendente' && $this->podeDecidir($user, $o->nivel_aprovacao),
            'podeEditar' => $o->user_id === $user->id || in_array($role, ['admin', 'diretor'], true),
            /*
             * ⚠️ Quem decide se o botão aparece é o SERVIDOR, não um v-if no Vue: a
             * mesma condição guarda a rota, e as duas precisam ser a mesma frase.
             */
            'podeEnviarAoPortal' => $portalHabilitado
                && $o->portal_pedido_id === null
                && $this->podeEnviarAoPortal($user, $o),
            /*
             * Botão DESABILITADO com a frase do que falta (margem, aceite do cliente ou o
             * "em breve" da homologação). Mostrar desabilitado em vez de esconder é
             * deliberado: diz ao vendedor o que destrava o pedido.
             */
            'portalBloqueio' => $portalHabilitado ? $this->bloqueioDoBotaoDoPortal($user, $o) : null,
            'portalPedidoId' => $o->portal_pedido_id,
            'portalErro' => $o->portal_erro,
            // Data que o ERP sugeriu ao recusar a anterior: o modal mostra a recusa e já
            // vem preenchido com ela.
            'portalDataSugerida' => GeradorDePedidoNoPortal::dataSugeridaNaRecusa($o->portal_erro),
            'portalEnviadoEm' => optional($o->portal_enviado_em)->format('d/m/Y H:i'),
            // O que o ERP decidiu, não o que foi pedido (ver GeradorDePedidoNoPortal).
            'portalEntregaPrevista' => $o->portal_resposta['deliveryTime'] ?? null,
            // O que o SIC decidiu depois de criado (webhook) — rótulo pronto do servidor.
            'portalStatusRotulo' => Orcamento::rotuloStatusPortal($o->portal_status),
            'portalStatusMotivo' => $o->portal_status_motivo,
            'portalStatusEm' => optional($o->portal_status_em)->format('d/m/Y H:i'),
            'portalRecusado' => $o->pedidoRecusadoNoPortal(),
            // Próximo clique reenvia o corpo congelado: o modal não pede data nova.
            'portalReenvio' => $o->temEnvioIncertoAoPortal(),
            'itens' => $o->itens->map(fn (OrcamentoItem $i) => [
                'id' => $i->id,
                'tipoItem' => $i->tipo_item,
                'codProduto' => $i->cod_produto,
                'descricao' => $i->descricao,
                'quantidade' => (float) $i->quantidade,
                'valorUnitario' => (float) $i->valor_unitario,
                'valorTotal' => (float) $i->valor_total,
                'precoTabela' => $i->preco_tabela !== null ? (float) $i->preco_tabela : null,
            ])->values(),
        ]);

        return Inertia::render('Orcamentos/Index', [
            'role' => $role,
            'portalHabilitado' => $portalHabilitado,
            // Teto do seletor de data do modal — a mesma data que o servidor valida.
            'portalEntregaMaxima' => self::entregaMaxima(),
            // A lista inteira só vai quando o modal do Portal existe nesta tela.
            'condicoesPagamento' => $portalHabilitado ? CondicoesPagamento::opcoes() : [],
            'podeExcluir' => in_array($role, ['admin', 'diretor'], true),
            'motivosRecusaCliente' => Orcamento::MOTIVOS_RECUSA_CLIENTE,
            'orcamentos' => $orcamentos,
            'kpis' => $kpis,
            'filaAprovacao' => self::FILA_POR_PERFIL[$role] ?? null,
            // Instante desta leitura: o "Aprovar todos" só alcança o que já existia aqui.
            'filaLidaEm' => now()->toIso8601String(),
            'filtros' => [
                'busca' => $busca,
                'status' => $status,
                'nivel' => $nivel,
                'etapa' => (string) $request->string('etapa'),
                'data_inicio' => $dataInicio,
                'data_fim' => $dataFim,
                'ver' => (string) $request->string('ver'),
            ],
            'visao' => $this->scopeResolver->visaoParaTela($user, $scope),
        ]);
    }

    public function exportar(Request $request): RedirectResponse
    {
        return $this->entregarPlanilha('orcamentos', $request);
    }

    /**
     * Escopo (user_id) + busca/status/nivel/data. Usado por index() (KPIs e lista) e
     * pelo CatalogoDeExportacoes.
     *
     * ⚠️ Público porque o CatalogoDeExportacoes monta a mesma query em dois contextos: a
     * requisição e o job de exportação. Uma segunda cópia divergiria da tela no dia em
     * que um filtro novo entrasse aqui (Regra de ouro nº 8).
     *
     * ⚠️ `comFacetas: false` é só para os KPIs do card, que DESENHAM a quebra por
     * status e por nível e por isso não podem filtrar por elas. Quem lista, conta
     * ou exporta sempre usa o padrão.
     */
    public function baseQuery(Request $request, bool $comFacetas = true): Builder
    {
        $user = $request->user();
        $role = $user->getRoleNames()->first();

        $scope = $this->scopeResolver->resolveDaRequest($user, $request);
        $semFiltro = in_array($role, ['admin', 'diretor'], true) && $scope['codVendedores'] === null;
        $usuarioIds = $this->scopeResolver->usuarioIds($user, $scope);

        $busca = trim((string) $request->string('busca'));
        $status = (string) $request->string('status');
        $nivel = (string) $request->string('nivel');
        $dataInicio = (string) $request->string('data_inicio');
        $dataFim = (string) $request->string('data_fim');

        $query = Orcamento::query();

        if (! $semFiltro) {
            $query->whereIn('user_id', $usuarioIds);
        }

        if ($busca !== '') {
            $query->where(function ($q) use ($busca) {
                $q->where('cliente_nome', 'like', "%{$busca}%")
                    ->orWhere('cliente_cnpj', 'like', "%{$busca}%");
            });
        }

        if ($comFacetas && $status !== '') {
            $query->where('status_gestor', $status);
        }

        if ($comFacetas && $nivel !== '') {
            $query->where('nivel_aprovacao', $nivel);
        }

        // Etapa do funil. Whitelist: valor fora da lista é ignorado, não vira condição.
        $etapa = (string) $request->string('etapa');
        if ($comFacetas && array_key_exists($etapa, Orcamento::ETAPAS)) {
            $query->whereRaw('('.Orcamento::sqlEtapa().') = ?', [$etapa]);
        }

        if ($dataInicio !== '') {
            $query->whereDate('created_at', '>=', $dataInicio);
        }

        if ($dataFim !== '') {
            $query->whereDate('created_at', '<=', $dataFim);
        }

        return $query;
    }

    /**
     * O funil: quantidade e valor por etapa, numa varredura só (`GROUP BY` da expressão de
     * `Orcamento::sqlEtapa()`). Como cada orçamento cai numa etapa só, `etapas` soma `total`.
     *
     * Além do funil, as duas contagens da fila de aprovação (o "com você" do diretor e do
     * supervisor), que são um recorte DENTRO de "aguardando margem".
     *
     * ⚠️ Recebe a query SEM as facetas que o funil desenha (etapa, margem, nível): um
     * filtro não se aplica à faceta que ele controla — mesma regra do card da Carteira.
     *
     * @return array{total: int, valorTotal: float, aguardandoSupervisor: int, aguardandoDiretor: int, valorAguardandoSupervisor: float, valorAguardandoDiretor: float, etapas: list<array{chave: string, rotulo: string, qtd: int, valor: float}>}
     */
    private function kpis(Builder $query): array
    {
        $linhas = $query->toBase()
            ->selectRaw('('.Orcamento::sqlEtapa().") AS etapa,
                COUNT(*) AS qtd,
                COALESCE(SUM(valor_total), 0) AS valor,
                COALESCE(SUM(status_gestor = 'pendente' AND nivel_aprovacao = 'supervisor'), 0) AS aguardando_supervisor,
                COALESCE(SUM(status_gestor = 'pendente' AND nivel_aprovacao = 'diretor'), 0) AS aguardando_diretor,
                COALESCE(SUM(IF(status_gestor = 'pendente' AND nivel_aprovacao = 'supervisor', valor_total, 0)), 0) AS valor_aguardando_supervisor,
                COALESCE(SUM(IF(status_gestor = 'pendente' AND nivel_aprovacao = 'diretor', valor_total, 0)), 0) AS valor_aguardando_diretor")
            // Pela expressão, não pelo alias: o only_full_group_by daqui já recusou alias.
            ->groupByRaw(Orcamento::sqlEtapa())
            ->get()
            ->keyBy('etapa');

        $etapas = [];
        foreach (Orcamento::ETAPAS as $chave => $rotulo) {
            $etapas[] = [
                'chave' => $chave,
                'rotulo' => $rotulo,
                'qtd' => (int) ($linhas[$chave]->qtd ?? 0),
                'valor' => (float) ($linhas[$chave]->valor ?? 0),
            ];
        }

        return [
            'total' => (int) $linhas->sum('qtd'),
            'valorTotal' => (float) $linhas->sum('valor'),
            'aguardandoSupervisor' => (int) $linhas->sum('aguardando_supervisor'),
            'aguardandoDiretor' => (int) $linhas->sum('aguardando_diretor'),
            'valorAguardandoSupervisor' => (float) $linhas->sum('valor_aguardando_supervisor'),
            'valorAguardandoDiretor' => (float) $linhas->sum('valor_aguardando_diretor'),
            'etapas' => $etapas,
        ];
    }

    /**
     * Mandar diretor/supervisor para a fila quando a URL não escolheu recorte nenhum.
     *
     * ⚠️ `filled()`, nunca `has()`: o "Limpar filtros" do Inertia manda `status=`
     * (chave presente, valor vazio). Com `has()` o redirect não dispararia e o
     * diretor voltaria a ver a base inteira depois de limpar — exatamente o
     * contrário do que a fila existe para fazer.
     */
    private function redirecionarParaFila(Request $request, string $role): ?RedirectResponse
    {
        $fila = self::FILA_POR_PERFIL[$role] ?? null;

        if ($fila === null) {
            return null;
        }

        if ($request->string('ver')->value() === 'todos') {
            return null;
        }

        if ($request->filled('status') || $request->filled('nivel') || $request->filled('etapa')) {
            return null;
        }

        return redirect()->route('orcamentos.index', array_merge($request->query(), $fila));
    }

    public function novo(Request $request): Response
    {
        $user = $request->user();
        $role = $user->getRoleNames()->first();
        $isAdmin = $role === 'admin';

        $prefillCliente = null;
        if ($request->filled('cliente_nome')) {
            $prefillCliente = [
                // A Carteira manda o id junto; sem ele o orçamento criado a partir de um
                // cliente da carteira nasceria sem vínculo e não viraria pedido.
                'clienteId' => $request->integer('cliente_id') ?: null,
                'codigoTotvs' => $request->integer('cliente_id')
                    ? Cliente::query()->find($request->integer('cliente_id'))?->codigoTotvs()
                    : null,
                'nome' => (string) $request->string('cliente_nome'),
                'cnpj' => (string) $request->string('cliente_cnpj'),
                'contato' => (string) $request->string('cliente_contato'),
            ];
        }

        $copiaDe = null;
        if ($request->filled('copiar_de')) {
            $origem = Orcamento::query()->with('itens')->findOrFail($request->integer('copiar_de'));
            abort_unless($this->podeVisualizar($user, $origem), 403);

            $copiaDe = $this->mapOrcamentoParaForm($origem, $isAdmin);
            // Cópia é sempre um documento novo: sem id, e validade recalculada a partir de hoje.
            unset($copiaDe['id']);
            $copiaDe['dataValidade'] = now()->addDays(5)->toDateString();
        }

        return Inertia::render('Orcamentos/Form', [
            'role' => $role,
            'isAdmin' => $isAdmin,
            'orcamento' => null,
            'prefillCliente' => $prefillCliente,
            'copiaDe' => $copiaDe,
            'materiasPrimas' => $isAdmin ? $this->materiasPrimasParaSelect() : [],
            'outrasInformacoesPadrao' => self::OUTRAS_INFORMACOES_PADRAO,
            'condicoesPagamento' => CondicoesPagamento::opcoes(),
        ]);
    }

    public function editar(Request $request, Orcamento $orcamento): Response
    {
        $user = $request->user();
        $role = $user->getRoleNames()->first();
        $isAdmin = $role === 'admin';

        abort_unless($orcamento->user_id === $user->id || in_array($role, ['admin', 'diretor'], true), 403);

        $orcamento->load('itens');

        return Inertia::render('Orcamentos/Form', [
            'role' => $role,
            'isAdmin' => $isAdmin,
            'orcamento' => $this->mapOrcamentoParaForm($orcamento, $isAdmin),
            'prefillCliente' => null,
            'copiaDe' => null,
            'materiasPrimas' => $isAdmin ? $this->materiasPrimasParaSelect() : [],
            'outrasInformacoesPadrao' => self::OUTRAS_INFORMACOES_PADRAO,
            'condicoesPagamento' => CondicoesPagamento::opcoes(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->sanitizarEtiquetaCalcParaNaoAdmin($request);
        $data = $this->validarOrcamento($request);

        DB::transaction(function () use ($request, $data) {
            $orcamento = Orcamento::create([
                'user_id' => $request->user()->id,
                'cliente_id' => $data['cliente_id'] ?? null,
                'cliente_nome' => $data['cliente_nome'],
                'cliente_cnpj' => $data['cliente_cnpj'] ?? null,
                'cliente_endereco' => $data['cliente_endereco'] ?? null,
                'cliente_municipio' => $data['cliente_municipio'] ?? null,
                'cliente_estado' => $data['cliente_estado'] ?? null,
                'cliente_cep' => $data['cliente_cep'] ?? null,
                'cliente_contato' => $data['cliente_contato'] ?? null,
                'condicao_pagamento_codigo' => $data['condicao_pagamento_codigo'],
                // A descrição oficial do Protheus, copiada: é o que PDF, tela, Excel e BI leem.
                'forma_pagamento' => CondicoesPagamento::descricaoDe($data['condicao_pagamento_codigo']),
                'tipo_frete' => $data['tipo_frete'],
                'tipo_venda' => $data['tipo_venda'],
                'tipo_produto_servico' => $data['tipo_produto_servico'],
                'valor_total' => 0,
                'data_validade' => $data['data_validade'] ?? null,
                'desconto_pct_max' => 0,
                'nivel_aprovacao' => 'nenhum',
                'status_gestor' => 'pendente',
                'lead_id' => $data['lead_id'] ?? null,
                'observacoes' => $data['observacoes'] ?? null,
                'variacao_producao_personalizado' => $data['variacao_producao_personalizado'] ?? null,
                'prazo_producao' => $data['prazo_producao'] ?? null,
                'garantia_imagem' => $data['garantia_imagem'] ?? null,
                'texto_importante' => $data['texto_importante'] ?? null,
            ]);

            $this->salvarItens($orcamento, $data['itens']);
            $this->recalcularAprovacao($orcamento, novo: true);

            /*
             * Auto-avanço do funil: orçamento emitido tira o lead de "Novo"/"Em contato".
             *
             * ⚠️ `avancarAutomaticamentePara` NUNCA retrocede nem toca lead com desfecho —
             * a regra mora no model Lead, porque o registro de contato usa a mesma.
             */
            $orcamento->lead?->avancarAutomaticamentePara(Lead::ETAPA_ORCAMENTO);
        });

        return redirect()->route('orcamentos.index');
    }

    public function update(Request $request, Orcamento $orcamento): RedirectResponse
    {
        $user = $request->user();
        abort_unless($orcamento->user_id === $user->id || in_array($user->getRoleNames()->first(), ['admin', 'diretor'], true), 403);

        $this->sanitizarEtiquetaCalcParaNaoAdmin($request);
        $data = $this->validarOrcamento($request);

        DB::transaction(function () use ($orcamento, $data) {
            $orcamento->update([
                'cliente_id' => $data['cliente_id'] ?? null,
                'cliente_nome' => $data['cliente_nome'],
                'cliente_cnpj' => $data['cliente_cnpj'] ?? null,
                'cliente_endereco' => $data['cliente_endereco'] ?? null,
                'cliente_municipio' => $data['cliente_municipio'] ?? null,
                'cliente_estado' => $data['cliente_estado'] ?? null,
                'cliente_cep' => $data['cliente_cep'] ?? null,
                'cliente_contato' => $data['cliente_contato'] ?? null,
                'condicao_pagamento_codigo' => $data['condicao_pagamento_codigo'],
                // A descrição oficial do Protheus, copiada: é o que PDF, tela, Excel e BI leem.
                'forma_pagamento' => CondicoesPagamento::descricaoDe($data['condicao_pagamento_codigo']),
                'tipo_frete' => $data['tipo_frete'],
                'tipo_venda' => $data['tipo_venda'],
                'tipo_produto_servico' => $data['tipo_produto_servico'],
                'data_validade' => $data['data_validade'] ?? null,
                'observacoes' => $data['observacoes'] ?? null,
                'variacao_producao_personalizado' => $data['variacao_producao_personalizado'] ?? null,
                'prazo_producao' => $data['prazo_producao'] ?? null,
                'garantia_imagem' => $data['garantia_imagem'] ?? null,
                'texto_importante' => $data['texto_importante'] ?? null,
            ]);

            $this->salvarItens($orcamento, $data['itens']);
            $this->recalcularAprovacao($orcamento, novo: false);

            /*
             * Editou depois do aceite: o cliente aceitou OUTRO documento (preço e itens
             * podem ter mudado), então volta a "aguardando". Depois de virar pedido não
             * mexe — o aceite é o registro de um pedido que já existe.
             */
            if ($orcamento->resposta_cliente !== null && ! $orcamento->foiEnviadoAoPortal()) {
                $orcamento->limparRespostaCliente();
            }
        });

        return redirect()->route('orcamentos.index');
    }

    /**
     * O vendedor registra se o cliente aceitou o orçamento — a qualquer momento, com a
     * margem aprovada ou não. Recusa exige motivo; "Outros" exige texto. Depois de virar
     * pedido trava (409): o aceite passa a ser o registro de um pedido que existe.
     */
    public function registrarRespostaCliente(Request $request, Orcamento $orcamento): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->podeRegistrarRespostaCliente($user, $orcamento), 403);
        abort_if($orcamento->foiEnviadoAoPortal(), 409);

        $dados = $request->validate([
            'resposta' => ['required', Rule::in(Orcamento::RESPOSTAS_CLIENTE)],
            'motivo' => ['nullable', 'required_if:resposta,recusado', Rule::in(array_keys(Orcamento::MOTIVOS_RECUSA_CLIENTE))],
            'motivo_texto' => ['nullable', 'required_if:motivo,outros', 'string', 'max:500'],
        ], [
            'resposta.required' => 'Diga se o cliente aceitou ou não.',
            'motivo.required_if' => 'Escolha o motivo da recusa.',
            'motivo_texto.required_if' => 'Descreva o motivo da recusa.',
        ]);

        $orcamento->registrarRespostaCliente(
            $user,
            $dados['resposta'],
            $dados['motivo'] ?? null,
            isset($dados['motivo_texto']) ? trim($dados['motivo_texto']) : null,
        );

        return back();
    }

    public function aprovar(Request $request, Orcamento $orcamento): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->podeDecidir($user, $orcamento->nivel_aprovacao), 403);

        if ($aviso = $this->avisoDeJaDecidido($orcamento, 'aprovado')) {
            return $aviso;
        }

        $this->registrarAprovacao($orcamento, $user);

        return back();
    }

    /**
     * Aprovar ou rejeitar o que já foi decidido não é erro de servidor: é clique duplo,
     * ou uma linha que outra pessoa resolveu enquanto a lista estava na tela. Até
     * 2026-11-11 isso era `abort(409)` e o supervisor via a tela "409 Conflict" do
     * Inertia no meio da fila.
     *
     * Já está no estado pedido → volta em silêncio (a lista recarrega certa). Está no
     * estado contrário → volta com o aviso de quem decidiu. Nunca decide de novo.
     */
    private function avisoDeJaDecidido(Orcamento $orcamento, string $pedido): ?RedirectResponse
    {
        if ($orcamento->status_gestor === 'pendente') {
            return null;
        }

        if ($orcamento->status_gestor === $pedido) {
            return back();
        }

        $quem = $orcamento->aprovadoPor?->display_name ?: $orcamento->aprovadoPor?->name;

        return back()->with('orcamentoAviso', [
            'tipo' => 'erro',
            'mensagem' => "O orçamento #{$orcamento->id} já tinha sido {$orcamento->status_gestor}"
                .($quem ? " por {$quem}" : '').'. Nada foi alterado.',
        ]);
    }

    /**
     * "Aprovar todos": aprova de uma vez a FILA de quem está logado — os pendentes do
     * nível dele (`FILA_POR_PERFIL`), dentro do escopo e dos filtros da tela (busca,
     * datas, vendedor). É o mesmo recorte do "N aguardando a sua aprovação", então o
     * número do botão é o número aprovado.
     *
     * ⚠️ Só a própria fila, nunca "tudo que eu poderia decidir": o diretor também pode
     * aprovar margem de nível supervisor, mas um clique em lote não deve passar por cima
     * da fila de outra pessoa.
     *
     * ⚠️ `ate` é o instante em que a tela foi montada. Orçamento criado ou editado depois
     * disso NÃO entra: quem confirma "aprovar 7" não pode aprovar um oitavo, nem um
     * desconto que mudou depois que ele olhou. O que ficar de fora continua na fila.
     */
    public function aprovarFila(Request $request): RedirectResponse
    {
        $user = $request->user();
        $fila = self::FILA_POR_PERFIL[$user->getRoleNames()->first()] ?? null;
        abort_if($fila === null, 403);

        $dados = $request->validate(['ate' => ['required', 'date']]);

        $pendentes = $this->baseQuery($request, comFacetas: false)
            ->where('status_gestor', $fila['status'])
            ->where('nivel_aprovacao', $fila['nivel'])
            ->where('updated_at', '<=', Carbon::parse($dados['ate'])->setTimezone(config('app.timezone')))
            ->with('user')
            ->get();

        DB::transaction(function () use ($pendentes, $user) {
            foreach ($pendentes as $orcamento) {
                $this->registrarAprovacao($orcamento, $user);
            }
        });

        $qtd = $pendentes->count();

        return back()->with('orcamentoAviso', [
            'tipo' => 'ok',
            'mensagem' => match ($qtd) {
                0 => 'Nenhum orçamento foi aprovado: a fila mudou desde que a tela foi aberta. Confira a lista.',
                1 => '1 orçamento aprovado.',
                default => "{$qtd} orçamentos aprovados.",
            },
        ]);
    }

    /** A aprovação de margem em si — única definição, usada pela linha e pelo lote. */
    private function registrarAprovacao(Orcamento $orcamento, User $aprovador): void
    {
        $orcamento->update([
            'status_gestor' => 'aprovado',
            'aprovado_por_id' => $aprovador->id,
            'aprovado_em' => now(),
            'motivo_rejeicao' => null,
        ]);

        $this->notificarDecisao($orcamento, aprovado: true);
    }

    public function rejeitar(Request $request, Orcamento $orcamento): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->podeDecidir($user, $orcamento->nivel_aprovacao), 403);

        if ($aviso = $this->avisoDeJaDecidido($orcamento, 'rejeitado')) {
            return $aviso;
        }

        $data = $request->validate([
            'motivo_rejeicao' => ['required', 'string', 'max:1000'],
        ]);

        $orcamento->update([
            'status_gestor' => 'rejeitado',
            'aprovado_por_id' => $user->id,
            'aprovado_em' => now(),
            'motivo_rejeicao' => $data['motivo_rejeicao'],
        ]);

        $this->notificarDecisao($orcamento, aprovado: false);

        return back();
    }

    /**
     * Transforma o orçamento aprovado em pedido no Portal Autopel.
     *
     * ⚠️ O trabalho é dividido em dois tempos DE PROPÓSITO (ver GeradorDePedidoNoPortal):
     * a validação do de-para e a montagem do payload rodam AQUI, síncronas, porque são
     * locais e é aqui que o vendedor precisa ver "falta o representante" ou "o CNPJ não
     * bate". Só a chamada HTTP vai para a fila — ela sozinha custa ~500 ms e estouraria
     * o orçamento de escrita da Regra de ouro nº 9.
     */
    public function enviarAoPortal(Request $request, Orcamento $orcamento, GeradorDePedidoNoPortal $gerador): RedirectResponse
    {
        /*
         * 404 e não 403: com a integração desligada esta rota não existe do ponto de
         * vista de quem usa. Nasce desligada — ligar por engano cria pedido de verdade.
         */
        abort_unless((bool) config('portal.habilitado'), 404);

        abort_unless($this->podeEnviarAoPortal($request->user(), $orcamento), 403);

        if ($orcamento->foiEnviadoAoPortal()) {
            return back()->with('portalAviso', [
                'tipo' => 'erro',
                'mensagem' => "Este orçamento já virou o pedido nº {$orcamento->portal_pedido_id} no Portal.",
            ]);
        }

        /*
         * A data de entrega e a transportadora são escolhidas no modal, na hora do envio.
         * Num reenvio de resultado incerto elas não se aplicam: vai o corpo congelado.
         * `after:today` é só o piso óbvio — quem valida a data de verdade é o ERP, que
         * recusa com 400 e devolve a próxima data válida.
         */
        $reenvio = $orcamento->temEnvioIncertoAoPortal();

        /*
         * Orçamento anterior ao campo "Tipo de venda" (2026-10-01) escolhe aqui, no modal
         * — o mesmo tratamento do frete em vez de obrigar a reabrir o formulário.
         */
        $pedeTipoVenda = ! $reenvio && $orcamento->tipo_venda === null;
        $pedeCondicao = ! $reenvio && $orcamento->condicao_pagamento_codigo === null;

        $dados = $request->validate([
            'data_entrega' => [
                $reenvio ? 'nullable' : 'required',
                'date_format:Y-m-d',
                'after:today',
                'before_or_equal:'.self::entregaMaxima(),
            ],
            'transportadora' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'tipo_venda' => [$pedeTipoVenda ? 'required' : 'nullable', Rule::in(Orcamento::TIPOS_VENDA)],
            'condicao_pagamento_codigo' => [$pedeCondicao ? 'required' : 'nullable', Rule::exists('condicoes_pagamento', 'codigo')->where('ativo', true)],
        ], [
            'data_entrega.required' => 'Informe a data de entrega desejada.',
            'data_entrega.after' => 'A data de entrega precisa ser depois de hoje.',
            'data_entrega.before_or_equal' => 'A data de entrega pode ser no máximo '
                .config('portal.entrega_max_meses').' meses à frente (até '
                .\Illuminate\Support\Carbon::parse(self::entregaMaxima())->format('d/m/Y').').',
            'transportadora.regex' => 'Use o código da transportadora no Protheus (só letras e números).',
            'tipo_venda.required' => 'Escolha o tipo de venda.',
            'condicao_pagamento_codigo.required' => 'Escolha a condição de pagamento.',
        ]);

        /*
         * Grava NO ORÇAMENTO, não só no pedido: é um atributo da venda, e o payload o lê
         * de lá (fonte única). Só preenche quando está vazio — o tipo escolhido no
         * formulário não é sobrescrito por um campo que o modal nem mostrou.
         */
        if ($pedeTipoVenda) {
            $orcamento->update(['tipo_venda' => $dados['tipo_venda']]);
        }

        // Mesma regra para a condição: grava no orçamento, junto com a descrição oficial.
        if ($pedeCondicao) {
            $orcamento->update([
                'condicao_pagamento_codigo' => $dados['condicao_pagamento_codigo'],
                'forma_pagamento' => CondicoesPagamento::descricaoDe($dados['condicao_pagamento_codigo']),
            ]);
        }

        try {
            $reaproveitou = $gerador->preparar($orcamento, (string) ($dados['data_entrega'] ?? ''), $dados['transportadora'] ?? null);
        } catch (PortalPedidoInvalidoException $e) {
            /*
             * Nada foi gravado. A mensagem é escrita para o vendedor e diz o que fazer,
             * não o nome do campo que falhou.
             */
            return back()->with('portalAviso', ['tipo' => 'erro', 'mensagem' => $e->getMessage()]);
        }

        // Quem clicou recebe o resultado pelo sino (ver GeradorDePedidoNoPortal::avisar).
        EnviarPedidoAoPortalJob::dispatch($orcamento->id, $request->user()->id);

        return back()->with('portalAviso', [
            'tipo' => 'ok',
            'mensagem' => $reaproveitou
                ? 'Reenviando a mesma requisição da tentativa anterior (com a mesma data de entrega). Se o pedido já tiver sido criado, o Portal devolve o mesmo número pelo sino.'
                : 'Enviando ao Portal. Você recebe o número do pedido e a data de entrega confirmada pelo sino em alguns segundos.',
        ]);
    }

    public function destroy(Request $request, Orcamento $orcamento): RedirectResponse
    {
        abort_unless(in_array($request->user()->getRoleNames()->first(), ['admin', 'diretor'], true), 403);

        $orcamento->delete();

        return back();
    }

    public function pdf(Request $request, Orcamento $orcamento): HttpResponse
    {
        abort_unless($this->podeVisualizar($request->user(), $orcamento), 403);

        $orcamento->load(['itens', 'user', 'aprovadoPor', 'cliente:id,cod_cliente,loja']);

        $itensCalculados = $orcamento->itens
            ->map(fn (OrcamentoItem $i) => $this->calculoService->calcularItem([
                'tipo_item' => $i->tipo_item,
                'valor_unitario' => (float) $i->valor_unitario,
                'valor_total' => (float) $i->valor_total,
                'calcula_ipi' => $i->calcula_ipi,
            ], $orcamento->tipo_produto_servico) + [
                'descricao' => $i->descricao,
                'codProduto' => $i->cod_produto,
                'quantidade' => (float) $i->quantidade,
                // Só aparece no PDF quando o orçamento mistura tipos (ver temTiposDeVendaMistos).
                'tipoVenda' => $i->tipoVendaEfetivo($orcamento),
            ])
            ->values();

        $resumo = $this->calculoService->resumo($itensCalculados);

        $pdf = Pdf::loadView('orcamentos.pdf', [
            'orcamento' => $orcamento,
            'itensCalculados' => $itensCalculados,
            'resumo' => $resumo,
        ]);
        $nomeArquivo = "orcamento-{$orcamento->id}.pdf";

        return $request->boolean('download')
            ? $pdf->download($nomeArquivo)
            : $pdf->stream($nomeArquivo);
    }

    public function buscarClientes(Request $request): JsonResponse
    {
        $q = trim((string) $request->string('q'));

        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $clientes = Cliente::query()
            ->where(function ($query) use ($q) {
                $query->where('cnpj', 'like', "%{$q}%")
                    ->orWhere('razao_social', 'like', "%{$q}%")
                    ->orWhere('nome_fantasia', 'like', "%{$q}%");
            })
            ->limit(10)
            ->get()
            ->map(fn (Cliente $c) => [
                'origem' => 'cliente',
                /*
                 * O id vem junto pelo MESMO motivo do `leadId` logo abaixo: sem ele o
                 * orçamento só copiava nome e CNPJ como texto, e sem vínculo real com
                 * `clientes` não há `cod_cliente` + `loja` — logo, não há como resolver
                 * o `clientId` do Portal. Era o que fazia todo orçamento falhar no
                 * primeiro passo de "Transformar em pedido".
                 */
                'clienteId' => $c->id,
                'codigoTotvs' => $c->codigoTotvs(),
                'nome' => $c->razao_social,
                'cnpj' => $c->cnpj,
                'telefone' => $c->telefone,
                'email' => $c->email,
                // Endereço do CNPJ orçado (sugestão do Vagner, 10/09/2026). Vem na
                // MESMA resposta da busca de propósito: uma ida ao servidor a menos, e
                // o vendedor nunca vê a folha meio preenchida.
                'endereco' => $c->endereco,
                'municipio' => $c->municipio,
                'estado' => $c->estado,
                'cep' => $c->cep,
            ]);

        $leads = Lead::query()
            ->visivel()
            ->where(function ($query) use ($q) {
                $query->where('cnpj', 'like', "%{$q}%")
                    ->orWhere('razao_social', 'like', "%{$q}%")
                    ->orWhere('nome_fantasia', 'like', "%{$q}%");
            })
            ->limit(10)
            ->get()
            ->map(fn (Lead $l) => [
                'origem' => 'lead',
                // O id vem junto para o formulário poder gravar o vínculo. Sem ele, o
                // orçamento só copiava nome e CNPJ como texto e o funil nunca sabia que
                // um orçamento tinha saído deste lead.
                'leadId' => $l->id,
                'nome' => $l->razao_social ?: $l->nome,
                'cnpj' => $l->cnpj,
                'telefone' => $l->telefone,
                'email' => $l->email,
                // Lead tem endereço e cidade próprios (vêm do formulário do site), mas
                // nunca CEP — a coluna não existe em `leads`.
                'endereco' => $l->endereco,
                'municipio' => $l->cidade,
                'estado' => $l->estado,
                'cep' => null,
            ]);

        return response()->json($clientes->concat($leads)->take(10)->values());
    }

    public function buscarProdutos(Request $request): JsonResponse
    {
        $q = trim((string) $request->string('q'));

        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $produtos = Produto::query()
            ->where(function ($query) use ($q) {
                $query->where('cod_produto', 'like', "%{$q}%")
                    ->orWhere('descricao', 'like', "%{$q}%");
            })
            ->limit(15)
            ->get(['cod_produto', 'descricao', 'categoria', 'preco_tabela'])
            ->map(fn (Produto $p) => [
                'codProduto' => $p->cod_produto,
                'descricao' => $p->descricao,
                'categoria' => $p->categoria,
                'precoTabela' => $p->preco_tabela !== null ? (float) $p->preco_tabela : null,
            ]);

        return response()->json($produtos);
    }

    /** @return array{cliente_nome: string, cliente_cnpj: ?string, cliente_contato: ?string, condicao_pagamento_codigo: string, tipo_frete: string, tipo_venda: string, tipo_produto_servico: string, data_validade: ?string, observacoes: ?string, variacao_producao_personalizado: ?string, prazo_producao: ?string, garantia_imagem: ?string, texto_importante: ?string, itens: array} */
    private function validarOrcamento(Request $request): array
    {
        $dados = $request->validate([
            'cliente_nome' => ['required', 'string', 'max:255'],
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'cliente_cnpj' => ['nullable', 'string', 'max:18'],
            'cliente_endereco' => ['nullable', 'string', 'max:255'],
            'cliente_municipio' => ['nullable', 'string', 'max:120'],
            'cliente_estado' => ['nullable', 'string', 'max:2'],
            'cliente_cep' => ['nullable', 'string', 'max:10'],
            'cliente_id' => ['nullable', 'integer', 'exists:clientes,id'],
            'cliente_contato' => ['nullable', 'string', 'max:255'],
            /*
             * Só condição ATIVA do Protheus: o Portal recusa qualquer outra, e o texto livre
             * ("COMBINAR", "30/60 após análise de crédito") era ~30% dos orçamentos.
             */
            'condicao_pagamento_codigo' => ['required', 'string', Rule::exists('condicoes_pagamento', 'codigo')->where('ativo', true)],
            'tipo_frete' => ['required', Rule::in(['CIF', 'FOB'])],
            /*
             * Sem valor pré-marcado no formulário, de propósito: consumo e revenda têm TES
             * e tributação diferentes, e um default faria o vendedor passar reto.
             */
            'tipo_venda' => ['required', Rule::in(Orcamento::TIPOS_VENDA)],
            'tipo_produto_servico' => ['required', Rule::in(['produto', 'servico'])],
            'data_validade' => ['nullable', 'date'],
            'observacoes' => ['nullable', 'string'],
            'variacao_producao_personalizado' => ['nullable', 'string', 'max:2000'],
            'prazo_producao' => ['nullable', 'string', 'max:255'],
            'garantia_imagem' => ['nullable', 'string', 'max:255'],
            'texto_importante' => ['nullable', 'string'],
            'itens' => ['required', 'array', 'min:1'],
            'itens.*.tipo_item' => ['required', Rule::in(['bobina', 'etiqueta', 'outro'])],
            'itens.*.cod_produto' => ['nullable', 'string', 'max:100'],
            'itens.*.descricao' => ['required', 'string', 'max:255'],
            'itens.*.quantidade' => ['required', 'numeric', 'min:0.01'],
            'itens.*.valor_unitario' => ['required', 'numeric', 'min:0'],
            'itens.*.preco_tabela' => ['nullable', 'numeric', 'min:0'],
            'itens.*.calcula_ipi' => ['nullable', 'boolean'],
            // Vazio = herda o tipo do orçamento. Ver OrcamentoItem::tipoVendaEfetivo().
            'itens.*.tipo_venda' => ['nullable', Rule::in(Orcamento::TIPOS_VENDA)],
            'itens.*.materia_prima_id' => ['nullable', 'integer', 'exists:etiquetas_materia_prima,id'],
            'itens.*.etiqueta_calc' => ['nullable', 'array'],
        ]);

        /*
         * Consumo e revenda no mesmo orçamento: o Portal recusaria o pedido com 409. Barra no
         * SALVAR, não só no "Transformar em pedido" — descobrir isso com o orçamento já
         * aceito pelo cliente obrigaria a refazer o documento.
         */
        $efetivos = collect($dados['itens'])->map(fn ($i) => ($i['tipo_venda'] ?? null) ?: $dados['tipo_venda']);
        if (Orcamento::tiposDeVendaConflitam($efetivos)) {
            throw ValidationException::withMessages([
                'itens' => 'Venda (consumo) e Venda (revenda) não podem estar no mesmo orçamento: o pedido no Portal só aceita um dos dois. Serviço pode ser misturado com qualquer um. Separe em dois orçamentos.',
            ]);
        }

        return $dados;
    }

    /**
     * Remove itens.*.etiqueta_calc do payload antes de validar/persistir quando quem
     * está enviando não é admin — os dados de custo/margem da calculadora de etiqueta
     * nunca devem ser aceitos de um perfil que não tem acesso à calculadora.
     */
    private function sanitizarEtiquetaCalcParaNaoAdmin(Request $request): void
    {
        if ($request->user()->getRoleNames()->first() === 'admin') {
            return;
        }

        $itens = collect($request->input('itens', []))
            ->map(fn ($item) => Arr::except($item, 'etiqueta_calc'))
            ->all();

        $request->merge(['itens' => $itens]);
    }

    /** @param array<int, array{tipo_item: string, cod_produto: ?string, descricao: string, quantidade: float|string, valor_unitario: float|string, preco_tabela: float|string|null, calcula_ipi?: bool|int|null, materia_prima_id?: ?int, etiqueta_calc?: ?array}> $itens */
    private function salvarItens(Orcamento $orcamento, array $itens): void
    {
        $orcamento->itens()->delete();

        $valorTotal = 0;
        foreach ($itens as $item) {
            $quantidade = (float) $item['quantidade'];
            $valorUnitario = (float) $item['valor_unitario'];
            $valorItemTotal = round($quantidade * $valorUnitario, 2);
            $valorTotal += $valorItemTotal;

            $tipoItem = $item['tipo_item'];
            // Vazio = herda o do orçamento (null no banco, não uma cópia do cabeçalho).
            $tipoVenda = ($item['tipo_venda'] ?? null) ?: null;
            // Etiqueta nunca incide IPI, e item marcado como serviço também não (serviço
            // não tem IPI), independente do que foi enviado.
            $calculaIpi = ($tipoItem === 'etiqueta' || $tipoVenda === 'servico')
                ? false
                : (bool) ($item['calcula_ipi'] ?? true);

            OrcamentoItem::create([
                'orcamento_id' => $orcamento->id,
                'tipo_item' => $tipoItem,
                'cod_produto' => $item['cod_produto'] ?? null,
                'descricao' => $item['descricao'],
                'quantidade' => $quantidade,
                'valor_unitario' => $valorUnitario,
                'valor_total' => $valorItemTotal,
                'preco_tabela' => $item['preco_tabela'] ?? null,
                'calcula_ipi' => $calculaIpi,
                'tipo_venda' => $tipoVenda,
                'etiqueta_calc' => $item['etiqueta_calc'] ?? null,
                'materia_prima_id' => $item['materia_prima_id'] ?? null,
            ]);
        }

        $orcamento->update(['valor_total' => $valorTotal]);
    }

    private function recalcularAprovacao(Orcamento $orcamento, bool $novo): void
    {
        $tipoProdutoServico = $orcamento->tipo_produto_servico;

        $itens = $orcamento->itens()->get(['tipo_item', 'valor_unitario', 'preco_tabela', 'calcula_ipi'])
            ->map(fn (OrcamentoItem $i) => [
                'valor_unitario' => $this->calculoService->baseParaDesconto($tipoProdutoServico, [
                    'valor_unitario' => (float) $i->valor_unitario,
                    'tipo_item' => $i->tipo_item,
                    'calcula_ipi' => $i->calcula_ipi,
                ]),
                'preco_tabela' => $i->preco_tabela,
            ]);

        $nivelAntigo = $orcamento->nivel_aprovacao;
        $statusAntigo = $orcamento->status_gestor;
        $novoNivel = $this->calculator->calcular($itens);
        $descontoMax = $this->calculator->maiorDesconto($itens);

        $update = [
            'desconto_pct_max' => $descontoMax,
            'nivel_aprovacao' => $novoNivel,
        ];

        if (! $novo && $statusAntigo === 'rejeitado') {
            // Uma rejeição já registrada nunca é reaberta automaticamente por uma edição.
        } elseif ($novoNivel === 'nenhum') {
            $update['status_gestor'] = 'aprovado';
            $update['aprovado_por_id'] = null;
            $update['aprovado_em'] = now();
        } elseif ($novo) {
            $update['status_gestor'] = 'pendente';
        } elseif ($statusAntigo === 'aprovado' && self::ORDEM_NIVEL[$novoNivel] > self::ORDEM_NIVEL[$nivelAntigo]) {
            $update['status_gestor'] = 'pendente';
            $update['aprovado_por_id'] = null;
            $update['aprovado_em'] = null;
        }

        $orcamento->update($update);

        $entrouPendenteAgora = ($update['status_gestor'] ?? null) === 'pendente';
        $trocouDeNivelAindaPendente = $statusAntigo === 'pendente' && $novoNivel !== $nivelAntigo;

        if ($novoNivel !== 'nenhum' && ($entrouPendenteAgora || $trocouDeNivelAindaPendente)) {
            $this->notificarAprovadores($orcamento);
        }
    }

    private function notificarAprovadores(Orcamento $orcamento): void
    {
        $orcamento->loadMissing('user.vendedorPerfil');

        foreach ($this->resolverAprovadores($orcamento) as $aprovador) {
            $this->notificacaoService->notificar(
                destinatario: $aprovador,
                tipo: 'orcamento_aprovacao_pendente',
                titulo: "Orçamento #{$orcamento->id} aguardando aprovação",
                mensagem: "{$orcamento->cliente_nome} — desconto de até {$orcamento->desconto_pct_max}%",
                link: route('orcamentos.index'),
            );
        }
    }

    /** @return Collection<int, User> */
    private function resolverAprovadores(Orcamento $orcamento): Collection
    {
        if ($orcamento->nivel_aprovacao === 'diretor') {
            return User::role(['diretor', 'admin'])->get();
        }

        $codSuper = $orcamento->user?->vendedorPerfil?->cod_super;

        if ($codSuper) {
            $supervisores = User::role('supervisor')
                ->whereHas('vendedorPerfil', fn ($q) => $q->where('cod_vendedor', $codSuper))
                ->get();

            if ($supervisores->isNotEmpty()) {
                return $supervisores;
            }
        }

        // Sem supervisor mapeado pro vendedor: cai pra admin/diretor, pra não deixar a aprovação órfã.
        return User::role(['diretor', 'admin'])->get();
    }

    private function notificarDecisao(Orcamento $orcamento, bool $aprovado): void
    {
        $orcamento->loadMissing('user');

        if ($orcamento->user_id === $orcamento->aprovado_por_id) {
            return;
        }

        $this->notificacaoService->notificar(
            destinatario: $orcamento->user,
            tipo: 'orcamento_decidido',
            titulo: $aprovado ? "Orçamento #{$orcamento->id} aprovado" : "Orçamento #{$orcamento->id} rejeitado",
            mensagem: $aprovado ? $orcamento->cliente_nome : ($orcamento->motivo_rejeicao ?? $orcamento->cliente_nome),
            link: route('orcamentos.editar', $orcamento),
        );
    }

    /**
     * Quem pode transformar o orçamento em pedido no Portal AGORA.
     *
     * ⚠️ A condição de APROVADO não é permissão, é regra de negócio, e por isso mora
     * aqui e não numa role: o pedido no Portal representa uma venda fechada, e mandar
     * orçamento pendente criaria rascunho para algo que a gestão ainda pode rejeitar.
     *
     * 🚧 **RESTRITO A ADMIN durante a homologação** (decisão do Tony, 2026-09-10).
     * Enquanto não se sabe se o "homolog" do Portal compartilha banco com produção, um
     * envio bem-sucedido pode virar pedido de verdade — então quem dispara tem que ser
     * quem sabe desfazer. Para os demais o botão aparece desabilitado como "em breve"
     * (ver `podeVerBotaoDoPortal`), o que também serve de aviso de que a função existe.
     *
     * **Para liberar geral**: trocar o `=== 'admin'` pela linha comentada abaixo, que é
     * a regra definitiva — dono do orçamento, admin ou diretor.
     */
    /**
     * Última data de entrega aceita ao transformar em pedido (Y-m-d). Uma definição só,
     * usada pela validação do envio e pelo `max` do seletor do modal.
     */
    private static function entregaMaxima(): string
    {
        return now()->addMonthsNoOverflow((int) config('portal.entrega_max_meses'))->toDateString();
    }

    /** Dono do orçamento, ou admin/diretor — a mesma regra de quem edita. */
    private function podeRegistrarRespostaCliente(User $user, Orcamento $orcamento): bool
    {
        return $orcamento->user_id === $user->id
            || in_array($user->getRoleNames()->first(), ['admin', 'diretor'], true);
    }

    /**
     * ⚠️ Margem aprovada E cliente aceitou (`bloqueioDoPedido()`). A mesma função guarda a
     * rota e decide o botão — se só o botão soubesse da trava, um POST direto passaria.
     */
    private function podeEnviarAoPortal(User $user, Orcamento $orcamento): bool
    {
        if ($orcamento->bloqueioDoPedido() !== null) {
            return false;
        }

        // Regra definitiva, hoje desativada:
        // return $orcamento->user_id === $user->id
        //     || in_array($user->getRoleNames()->first(), ['admin', 'diretor'], true);

        return $user->getRoleNames()->first() === 'admin';
    }

    /**
     * Quem VERÁ o botão quando a homologação terminar — é a audiência da etiqueta
     * "em breve". Mantida separada de `podeEnviarAoPortal` de propósito: quando a
     * restrição cair, esta continua sendo a regra de quem enxerga, e some só o rótulo.
     */
    private function podeVerBotaoDoPortal(User $user, Orcamento $orcamento): bool
    {
        return $orcamento->user_id === $user->id
            || in_array($user->getRoleNames()->first(), ['admin', 'diretor'], true);
    }

    /**
     * Frase do botão "Transformar em pedido" DESABILITADO — null quando ele não aparece
     * desabilitado (está liberado, já virou pedido, ou a pessoa nem o veria).
     *
     * Diz QUAL das duas aprovações falta; só cai no "em breve" da homologação quando as
     * duas já estão dadas.
     */
    private function bloqueioDoBotaoDoPortal(User $user, Orcamento $orcamento): ?string
    {
        if ($orcamento->foiEnviadoAoPortal()
            || $this->podeEnviarAoPortal($user, $orcamento)
            || ! $this->podeVerBotaoDoPortal($user, $orcamento)) {
            return null;
        }

        return $orcamento->bloqueioDoPedido()
            ?? 'Transformar em pedido — em breve (em homologação com o time).';
    }

    private function podeDecidir(User $user, string $nivel): bool
    {
        $role = $user->getRoleNames()->first();

        if ($nivel === 'diretor') {
            return in_array($role, ['admin', 'diretor'], true);
        }

        return in_array($role, ['admin', 'diretor', 'supervisor'], true);
    }

    private function podeVisualizar(User $user, Orcamento $orcamento): bool
    {
        $role = $user->getRoleNames()->first();
        $scope = $this->scopeResolver->resolve($user, null, null);

        if (in_array($role, ['admin', 'diretor'], true) && $scope['codVendedores'] === null) {
            return true;
        }

        $usuarioIds = $this->scopeResolver->usuarioIds($user, $scope);

        return in_array($orcamento->user_id, $usuarioIds, true);
    }

    private function classificarValidade(?Carbon $dataValidade): string
    {
        if (! $dataValidade) {
            return 'sem_validade';
        }

        $hoje = now()->toDateString();
        $em7Dias = now()->addDays(7)->toDateString();
        $data = $dataValidade->toDateString();

        return match (true) {
            $data < $hoje => 'vencido',
            $data <= $em7Dias => 'proximo',
            default => 'no_prazo',
        };
    }

    /** @return array{id: int, statusGestor: string, clienteNome: string, clienteCnpj: ?string, clienteContato: ?string, formaPagamento: ?string, condicaoPagamentoCodigo: ?string, tipoFrete: ?string, tipoVenda: ?string, tipoProdutoServico: string, dataValidade: ?string, observacoes: ?string, variacaoProducaoPersonalizado: ?string, prazoProducao: ?string, garantiaImagem: ?string, textoImportante: ?string, itens: array} */
    private function mapOrcamentoParaForm(Orcamento $orcamento, bool $isAdmin): array
    {
        $endereco = $orcamento->enderecoDoDocumento();

        return [
            'id' => $orcamento->id,
            'statusGestor' => $orcamento->status_gestor,
            // Sem isto, reeditar um orçamento perderia o vínculo com o lead de origem.
            'leadId' => $orcamento->lead_id,
            // Idem para o cliente — e aqui perder o vínculo custa mais: sem ele o
            // orçamento deixa de poder virar pedido no Portal.
            'clienteId' => $orcamento->cliente_id,
            // Só leitura: deriva do vínculo, não é digitado. Orçamento sem vínculo
            // (lead, digitado à mão, histórico do legado) fica sem código.
            'codigoTotvs' => $orcamento->cliente?->codigoTotvs(),
            'clienteNome' => $orcamento->cliente_nome,
            'clienteCnpj' => $orcamento->cliente_cnpj,
            /*
             * Endereço pela MESMA porta que a tela e o PDF usam — inclusive o fallback.
             * Abrir um orçamento anterior a esta feature mostra o endereço atual do
             * cliente já preenchido no formulário, e salvar converte esse valor em
             * cópia. É assim que o histórico ganha snapshot: pelo uso, sem backfill.
             */
            'clienteEndereco' => $endereco['logradouro'],
            'clienteMunicipio' => $endereco['municipio'],
            'clienteEstado' => $endereco['estado'],
            'clienteCep' => $endereco['cep'],
            'clienteContato' => $orcamento->cliente_contato,
            'formaPagamento' => $orcamento->forma_pagamento,
            /*
             * Orçamento anterior à lista do Protheus tem só o texto: o servidor sugere a
             * condição de mesma descrição, e o vendedor confirma ao salvar.
             */
            'condicaoPagamentoCodigo' => $orcamento->condicao_pagamento_codigo
                ?? CondicoesPagamento::sugerirCodigo($orcamento->forma_pagamento),
            'tipoFrete' => $orcamento->tipo_frete,
            'tipoVenda' => $orcamento->tipo_venda,
            'tipoProdutoServico' => $orcamento->tipo_produto_servico,
            'dataValidade' => optional($orcamento->data_validade)->format('Y-m-d'),
            'observacoes' => $orcamento->observacoes,
            'variacaoProducaoPersonalizado' => $orcamento->variacao_producao_personalizado,
            'prazoProducao' => $orcamento->prazo_producao,
            'garantiaImagem' => $orcamento->garantia_imagem,
            'textoImportante' => $orcamento->texto_importante,
            'itens' => $orcamento->itens->map(fn (OrcamentoItem $i) => Arr::except([
                'id' => $i->id,
                /*
                 * ⚠️ Os 2.127 orçamentos importados do legado têm `tipo_item` NULO em
                 * todos os itens (o legado não tinha o conceito). Mandar null para o
                 * formulário fazia `itens.*.tipo_item` falhar na validação sem mensagem
                 * nenhuma na tela: copiar ou editar um orçamento antigo e clicar em salvar
                 * "não fazia nada". 'outro' é o mesmo default de item novo — o registro
                 * histórico continua como está; só o documento salvo a partir dele
                 * ganha o tipo.
                 */
                'tipoItem' => $i->tipo_item ?? 'outro',
                'codProduto' => $i->cod_produto,
                'descricao' => $i->descricao,
                'quantidade' => (float) $i->quantidade,
                'valorUnitario' => (float) $i->valor_unitario,
                'precoTabela' => $i->preco_tabela !== null ? (float) $i->preco_tabela : null,
                'calculaIpi' => (bool) $i->calcula_ipi,
                'tipoVenda' => $i->tipo_venda,
                'etiquetaCalc' => $i->etiqueta_calc,
                'materiaPrimaId' => $i->materia_prima_id,
            ], $isAdmin ? [] : ['etiquetaCalc', 'materiaPrimaId']))->values(),
        ];
    }

    /** @return array<int, array{id: int, descMp: string, categoria: ?string, fabricante: ?string, precoM2: float}> */
    private function materiasPrimasParaSelect(): array
    {
        return EtiquetaMateriaPrima::query()
            ->ativa()
            ->orderBy('desc_mp')
            ->get()
            ->map(fn ($mp) => [
                'id' => $mp->id,
                'descMp' => $mp->desc_mp,
                'categoria' => $mp->categoria,
                'fabricante' => $mp->fabricante,
                'precoM2' => (float) $mp->preco_m2,
            ])
            ->values()
            ->all();
    }
}
