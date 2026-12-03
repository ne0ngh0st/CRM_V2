<?php

use App\Http\Controllers\AtualizacaoDadosController;
use App\Http\Controllers\CadastroController;
use App\Http\Controllers\CarteiraController;
use App\Http\Controllers\CatalogoFacaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailEnviadoController;
use App\Http\Controllers\EquipeController;
use App\Http\Controllers\EtiquetaMateriaPrimaController;
use App\Http\Controllers\ExportacaoController;
use App\Http\Controllers\IaAdminController;
use App\Http\Controllers\IaController;
use App\Http\Controllers\InicioController;
use App\Http\Controllers\IntranetController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\MetaController;
use App\Http\Controllers\NotificacaoController;
use App\Http\Controllers\ObservacaoController;
use App\Http\Controllers\OrcamentoController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SegmentoController;
use App\Http\Controllers\SimulacaoController;
use App\Http\Controllers\SugestaoController;
use App\Http\Controllers\TabelaPrecoController;
use App\Http\Controllers\VisaoController;
use App\Http\Controllers\VisaoDiretor\MaioresPorSegmentoController;
use App\Http\Controllers\VisaoDiretor\MaioresRedesController;
use App\Http\Controllers\CotacaoController;
use App\Http\Controllers\VisaoGestorController;
use App\Http\Middleware\VisaoDiretorHabilitada;
use Illuminate\Support\Facades\Route;

Route::get('/', InicioController::class)->name('inicio');

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/foto', [ProfileController::class, 'updateFoto'])->name('profile.foto.update');
    Route::delete('/profile/foto', [ProfileController::class, 'destroyFoto'])->name('profile.foto.destroy');

    Route::get('/notificacoes', [NotificacaoController::class, 'index'])->name('notificacoes.index');
    // Histórico: inclui as já lidas, que somem do sino. `index` acima é o JSON do sino.
    Route::get('/notificacoes/historico', [NotificacaoController::class, 'historico'])->name('notificacoes.historico');
    Route::post('/notificacoes/marcar-todas', [NotificacaoController::class, 'marcarTodas'])->name('notificacoes.marcarTodas');
    Route::post('/notificacoes/{notificacao}/marcar-lida', [NotificacaoController::class, 'marcarLida'])->name('notificacoes.marcarLida');

    Route::get('/sugestoes', [SugestaoController::class, 'index'])->name('sugestoes.index');
    Route::post('/sugestoes', [SugestaoController::class, 'store'])->name('sugestoes.store');
    Route::patch('/sugestoes/{sugestao}/status', [SugestaoController::class, 'updateStatus'])->name('sugestoes.status');
    Route::patch('/sugestoes/{sugestao}/visibilidade', [SugestaoController::class, 'toggleVisibilidade'])->name('sugestoes.visibilidade');
    Route::delete('/sugestoes/{sugestao}', [SugestaoController::class, 'destroy'])->name('sugestoes.destroy');

    Route::get('/pedidos-abertos', [PedidoController::class, 'index'])->name('pedidos.index');
    Route::post('/pedidos-abertos/exportar', [PedidoController::class, 'exportarAbertos'])->name('pedidos.exportar');
    Route::get('/pedidos-emitidos', [PedidoController::class, 'emitidos'])->name('pedidos.emitidos');
    Route::post('/pedidos-emitidos/exportar', [PedidoController::class, 'exportarEmitidos'])->name('pedidos.exportarEmitidos');

    Route::get('/carteira', [CarteiraController::class, 'index'])->name('carteira.index');
    /*
     * ⚠️ TODO endpoint de exportação é POST, não GET, e isso não é purismo REST: pedir uma
     * planilha CRIA um registro em `exportacoes` e pode enfileirar um job. Como GET, um
     * prefetch do navegador ou um link colado em conversa geraria arquivo sozinho.
     */
    Route::post('/carteira/exportar', [CarteiraController::class, 'exportar'])->name('carteira.exportar');

    // Meus downloads: a única forma de reaver uma planilha depois que a notificação sai
    // do sino. Aberta a todos os perfis — cada um vê só as próprias.
    Route::get('/exportacoes', [ExportacaoController::class, 'index'])->name('exportacoes.index');
    Route::get('/exportacoes/{exportacao}/download', [ExportacaoController::class, 'download'])->name('exportacoes.download');
    /*
     * As filiais de um cliente, para a linha expansível da Carteira agrupada.
     *
     * ⚠️ Declarada ANTES das rotas `{cliente}` e com o segmento literal `cliente/` no
     * caminho: o `{cliente}` das outras é model binding por `id`, e aqui o parâmetro é o
     * `cod_cliente` (texto, não único na tabela). Sem o literal, uma futura rota de três
     * segmentos passaria a competir com esta e o binding tentaria achar um cliente de id
     * "cliente" — mesmo cuidado de `leads.funil.mais`.
     */
    Route::get('/carteira/cliente/{codCliente}/filiais', [CarteiraController::class, 'filiais'])->name('carteira.filiais');

    Route::get('/carteira/{cliente}/detalhes', [CarteiraController::class, 'detalhes'])->name('carteira.detalhes');
    // Consulta externa (API pública da Receita): o throttle protege a cota das fontes
    // gratuitas de alguém clicando "atualizar" em sequência, não o nosso servidor.
    Route::get('/carteira/{cliente}/cartao-cnpj', [CarteiraController::class, 'cartaoCnpj'])
        ->middleware('throttle:30,1')
        ->name('carteira.cartaoCnpj');
    // E-mail ao Cadastro pedindo para inativar cliente com CNPJ irregular na Receita.
    // Throttle: cada clique manda e-mail para o setor de verdade.
    Route::post('/carteira/{cliente}/solicitar-inativacao', [CarteiraController::class, 'solicitarInativacao'])
        ->middleware('throttle:20,1')
        ->name('carteira.solicitarInativacao');
    Route::post('/carteira/{cliente}/motivo-inatividade', [CarteiraController::class, 'registrarMotivoInatividade'])->name('carteira.motivoInatividade');
    Route::post('/carteira/{cliente}/ligacao', [CarteiraController::class, 'registrarLigacao'])->name('carteira.ligacao');
    Route::post('/carteira/{cliente}/agendamento', [CarteiraController::class, 'registrarAgendamento'])->name('carteira.agendamento');
    Route::patch('/carteira/agendamentos/{agendamento}', [CarteiraController::class, 'atualizarAgendamento'])->name('carteira.agendamentoStatus');

    Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    Route::post('/leads/exportar', [LeadController::class, 'exportar'])->name('leads.exportar');
    Route::post('/leads/wordpress/teste', [LeadController::class, 'enviarTesteWordpress'])->name('leads.wordpress.teste');
    // ⚠️ Antes de /leads/{lead}: senão o model binding tentaria achar um lead chamado
    // "funil" e devolveria 404. Mesma armadilha da rota de encerrar simulação.
    Route::get('/leads/funil/mais', [LeadController::class, 'maisDoFunil'])->name('leads.funil.mais');
    Route::patch('/leads/{lead}/etapa', [LeadController::class, 'moverEtapa'])->name('leads.etapa');
    Route::get('/leads/{lead}/captura', [LeadController::class, 'capturaWordpress'])->name('leads.captura');
    // Mesmo throttle do cartão da Carteira: protege a cota das fontes gratuitas.
    Route::get('/leads/{lead}/cartao-cnpj', [LeadController::class, 'cartaoCnpj'])
        ->middleware('throttle:30,1')
        ->name('leads.cartaoCnpj');
    Route::post('/leads/{lead}/ligacao', [LeadController::class, 'registrarLigacao'])->name('leads.ligacao');
    Route::post('/leads/{lead}/agendamento', [LeadController::class, 'registrarAgendamento'])->name('leads.agendamento');
    Route::patch('/leads/agendamentos/{agendamento}', [LeadController::class, 'atualizarAgendamento'])->name('leads.agendamentoStatus');
    Route::delete('/leads/{lead}', [LeadController::class, 'excluir'])->name('leads.destroy');

    Route::get('/tabela-precos', [TabelaPrecoController::class, 'index'])->name('tabela-precos.index');
    Route::post('/tabela-precos/exportar', [TabelaPrecoController::class, 'exportar'])->name('tabela-precos.exportar');

    /*
     * Cotação (lista do cliente × estoque de revenda). Gate `usar-cotacao` nas rotas; o
     * controller confere ainda o dono de cada cotação. ⚠️ As rotas literais
     * (`exportar`, `produtos`, `itens/...`) ficam ANTES de `/cotacoes/{cotacao}`, senão
     * o model binding tenta achar uma cotação chamada "exportar".
     */
    Route::middleware('can:usar-cotacao')->group(function () {
        Route::get('/cotacoes', [CotacaoController::class, 'index'])->name('cotacoes.index');
        Route::post('/cotacoes', [CotacaoController::class, 'store'])->name('cotacoes.store');
        Route::post('/cotacoes/{cotacao}/aba', [CotacaoController::class, 'escolherAba'])->name('cotacoes.aba');
        Route::post('/cotacoes/exportar', [CotacaoController::class, 'exportar'])->name('cotacoes.exportar');
        Route::get('/cotacoes/produtos', [CotacaoController::class, 'buscarProduto'])->name('cotacoes.produtos');
        Route::post('/cotacoes/itens/{item}/decidir', [CotacaoController::class, 'decidir'])->name('cotacoes.itens.decidir');
        Route::post('/cotacoes/itens/{item}/desfazer', [CotacaoController::class, 'esquecer'])->name('cotacoes.itens.desfazer');
        Route::get('/cotacoes/{cotacao}', [CotacaoController::class, 'show'])->name('cotacoes.show');
        Route::get('/cotacoes/{cotacao}/conferir', [CotacaoController::class, 'conferir'])->name('cotacoes.conferir');
    });

    /*
     * Assistente de IA (docs/ia-assistente.md). Gate `usar-ia`: admin sempre; os demais
     * só com IA_HABILITADO e o e-mail na lista de beta testers. A pergunta só grava e
     * enfileira — a resposta chega pelo canal do Reverb (ou pelo polling de `mensagem`).
     * A tela admin (chamados e uso) confere o perfil no controller.
     */
    Route::middleware('can:usar-ia')->prefix('ia')->name('ia.')->group(function () {
        Route::get('/', [IaController::class, 'tela'])->name('tela');
        Route::post('/mensagens', [IaController::class, 'enviar'])->middleware('throttle:10,1')->name('enviar');
        Route::get('/mensagens/{mensagem}', [IaController::class, 'mensagem'])->name('mensagem');
        Route::patch('/mensagens/{mensagem}/avaliacao', [IaController::class, 'avaliar'])->name('avaliar');
        Route::post('/mensagens/{mensagem}/parar', [IaController::class, 'parar'])->name('parar');
        Route::get('/conversas', [IaController::class, 'conversas'])->name('conversas');
        Route::get('/conversas/{conversa}', [IaController::class, 'conversa'])->name('conversa');
    });
    Route::get('/ia/admin', [IaAdminController::class, 'index'])->name('ia.admin');
    Route::get('/ia/admin/conversas/{conversa}', [IaAdminController::class, 'conversa'])->name('ia.admin.conversa');
    Route::post('/ia/admin/chamados/{chamado}/responder', [IaAdminController::class, 'responder'])->name('ia.admin.responder');

    Route::get('/catalogo-facas', [CatalogoFacaController::class, 'index'])->name('catalogo-facas.index');
    // CRUD admin-only (checado no controller, como no EtiquetaMateriaPrimaController).
    Route::post('/catalogo-facas', [CatalogoFacaController::class, 'store'])->name('catalogo-facas.store');
    Route::post('/catalogo-facas/recursos/{recurso}/excluir', [CatalogoFacaController::class, 'destroyRecurso'])->name('catalogo-facas.recursos.destroy');
    Route::post('/catalogo-facas/{faca}/recursos', [CatalogoFacaController::class, 'storeRecurso'])->name('catalogo-facas.recursos.store');
    Route::patch('/catalogo-facas/{faca}', [CatalogoFacaController::class, 'update'])->name('catalogo-facas.update');
    Route::delete('/catalogo-facas/{faca}', [CatalogoFacaController::class, 'destroy'])->name('catalogo-facas.destroy');

    /*
     * Intranet. Ler é para todos; publicar, editar e anexar são checados no controller
     * (`IntranetPublicacao::podePublicar` / `podeSerGerenciadaPor`), como no Catálogo de Facas.
     *
     * ⚠️ As rotas literais (`/nova`, `/previa`, `/anexos/...`) ficam ANTES de
     * `/intranet/{publicacao}`: depois dela, o model binding tentaria achar uma publicação
     * chamada "nova" e responderia 404 — mesmo caso do `/simulacao/encerrar`.
     */
    Route::get('/intranet', [IntranetController::class, 'index'])->name('intranet.index');
    Route::get('/intranet/nova', [IntranetController::class, 'create'])->name('intranet.create');
    Route::post('/intranet', [IntranetController::class, 'store'])->name('intranet.store');
    Route::post('/intranet/previa', [IntranetController::class, 'previa'])->name('intranet.previa');
    Route::get('/intranet/anexos/{anexo}', [IntranetController::class, 'baixarAnexo'])->name('intranet.anexos.baixar');
    Route::delete('/intranet/anexos/{anexo}', [IntranetController::class, 'destroyAnexo'])->name('intranet.anexos.destroy');
    Route::get('/intranet/{publicacao}', [IntranetController::class, 'show'])->name('intranet.show');
    Route::get('/intranet/{publicacao}/editar', [IntranetController::class, 'edit'])->name('intranet.edit');
    Route::put('/intranet/{publicacao}', [IntranetController::class, 'update'])->name('intranet.update');
    Route::delete('/intranet/{publicacao}', [IntranetController::class, 'destroy'])->name('intranet.destroy');
    Route::post('/intranet/{publicacao}/ciente', [IntranetController::class, 'ciente'])->name('intranet.ciente');
    Route::post('/intranet/{publicacao}/anexos', [IntranetController::class, 'storeAnexo'])->name('intranet.anexos.store');

    Route::get('/cadastros', [CadastroController::class, 'index'])->name('cadastros.index');
    Route::get('/cadastros/titularidade', [CadastroController::class, 'titularidade'])->name('cadastros.titularidade');
    // CNPJ só com dígitos no caminho (não na query): o modal acrescenta `?atualizar=1` na URL.
    Route::get('/cadastros/cartao-cnpj/{cnpj}', [CadastroController::class, 'cartaoCnpj'])
        ->where('cnpj', '[0-9]{14}')
        ->middleware('throttle:30,1')
        ->name('cadastros.cartaoCnpj');
    Route::get('/cadastros/lead-por-cnpj/{cnpj}', [CadastroController::class, 'leadPorCnpj'])
        ->where('cnpj', '[0-9]{14}')
        ->name('cadastros.leadPorCnpj');
    Route::post('/cadastros/exportar', [CadastroController::class, 'exportar'])->name('cadastros.exportar');
    Route::post('/cadastros/bobinas', [CadastroController::class, 'storeBobina'])->name('cadastros.bobinas.store');
    Route::get('/cadastros/bobinas/{bobina}/pdf', [CadastroController::class, 'pdfBobina'])->name('cadastros.bobinas.pdf');
    Route::post('/cadastros/bobinas/{bobina}/enviar', [CadastroController::class, 'enviarBobina'])->name('cadastros.bobinas.enviar');
    Route::delete('/cadastros/bobinas/{bobina}', [CadastroController::class, 'destroyBobina'])->name('cadastros.bobinas.destroy');
    Route::post('/cadastros/etiquetas', [CadastroController::class, 'storeEtiqueta'])->name('cadastros.etiquetas.store');
    Route::get('/cadastros/etiquetas/{etiqueta}/pdf', [CadastroController::class, 'pdfEtiqueta'])->name('cadastros.etiquetas.pdf');
    Route::post('/cadastros/etiquetas/{etiqueta}/enviar', [CadastroController::class, 'enviarEtiqueta'])->name('cadastros.etiquetas.enviar');
    Route::delete('/cadastros/etiquetas/{etiqueta}', [CadastroController::class, 'destroyEtiqueta'])->name('cadastros.etiquetas.destroy');
    Route::post('/cadastros/clientes', [CadastroController::class, 'storeCliente'])->name('cadastros.clientes.store');
    Route::delete('/cadastros/clientes/{cliente}', [CadastroController::class, 'destroyCliente'])->name('cadastros.clientes.destroy');
    Route::post('/cadastros/leads', [CadastroController::class, 'storeLead'])->name('cadastros.leads.store');
    Route::delete('/cadastros/leads/{lead}', [CadastroController::class, 'destroyLead'])->name('cadastros.leads.destroy');

    Route::get('/orcamentos', [OrcamentoController::class, 'index'])->name('orcamentos.index');
    Route::post('/orcamentos/exportar', [OrcamentoController::class, 'exportar'])->name('orcamentos.exportar');
    Route::post('/orcamentos/aprovar-fila', [OrcamentoController::class, 'aprovarFila'])->name('orcamentos.aprovarFila');
    Route::get('/orcamentos/novo', [OrcamentoController::class, 'novo'])->name('orcamentos.novo');
    Route::get('/orcamentos/busca-clientes', [OrcamentoController::class, 'buscarClientes'])->name('orcamentos.buscaClientes');
    Route::get('/orcamentos/busca-produtos', [OrcamentoController::class, 'buscarProdutos'])->name('orcamentos.buscaProdutos');

    Route::get('/orcamentos/materia-prima', [EtiquetaMateriaPrimaController::class, 'index'])->name('etiquetas.materiaPrima.index');
    Route::post('/orcamentos/materia-prima', [EtiquetaMateriaPrimaController::class, 'store'])->name('etiquetas.materiaPrima.store');
    Route::patch('/orcamentos/materia-prima/{materiaPrima}', [EtiquetaMateriaPrimaController::class, 'update'])->name('etiquetas.materiaPrima.update');
    Route::delete('/orcamentos/materia-prima/{materiaPrima}', [EtiquetaMateriaPrimaController::class, 'destroy'])->name('etiquetas.materiaPrima.destroy');
    Route::post('/orcamentos/etiquetas/calcular', [EtiquetaMateriaPrimaController::class, 'calcular'])->name('etiquetas.calcular');

    Route::post('/orcamentos', [OrcamentoController::class, 'store'])->name('orcamentos.store');
    Route::get('/orcamentos/{orcamento}/editar', [OrcamentoController::class, 'editar'])->name('orcamentos.editar');
    Route::patch('/orcamentos/{orcamento}', [OrcamentoController::class, 'update'])->name('orcamentos.update');
    Route::patch('/orcamentos/{orcamento}/aprovar', [OrcamentoController::class, 'aprovar'])->name('orcamentos.aprovar');
    Route::patch('/orcamentos/{orcamento}/rejeitar', [OrcamentoController::class, 'rejeitar'])->name('orcamentos.rejeitar');
    Route::patch('/orcamentos/{orcamento}/resposta-cliente', [OrcamentoController::class, 'registrarRespostaCliente'])->name('orcamentos.respostaCliente');
    // Transforma o orçamento APROVADO em pedido no Portal Autopel. POST porque cria
    // registro do outro lado — e a rota responde 404 com a integração desligada.
    Route::post('/orcamentos/{orcamento}/portal', [OrcamentoController::class, 'enviarAoPortal'])->name('orcamentos.portal');
    Route::delete('/orcamentos/{orcamento}', [OrcamentoController::class, 'destroy'])->name('orcamentos.destroy');
    Route::get('/orcamentos/{orcamento}/pdf', [OrcamentoController::class, 'pdf'])->name('orcamentos.pdf');

    Route::get('/observacoes', [ObservacaoController::class, 'index'])->name('observacoes.index');
    Route::get('/observacoes/cliente/{cliente}', [ObservacaoController::class, 'porCliente'])->name('observacoes.porCliente');
    Route::get('/observacoes/lead/{lead}', [ObservacaoController::class, 'porLead'])->name('observacoes.porLead');
    Route::post('/observacoes', [ObservacaoController::class, 'store'])->name('observacoes.store');
    Route::patch('/observacoes/{observacao}/fixar', [ObservacaoController::class, 'togglePin'])->name('observacoes.fixar');

    Route::get('/equipe', [EquipeController::class, 'index'])->name('equipe.index');
    Route::get('/equipe/segmentos', [EquipeController::class, 'segmentos'])->name('equipe.segmentos');
    Route::post('/equipe/exportar', [EquipeController::class, 'exportar'])->name('equipe.exportar');
    Route::post('/equipe', [EquipeController::class, 'store'])->name('equipe.store');
    Route::patch('/equipe/supervisor-massa', [EquipeController::class, 'reatribuirSupervisorMassa'])->name('equipe.supervisorMassa');
    Route::patch('/equipe/{usuario}/segmentos', [EquipeController::class, 'atualizarSegmentos'])->name('equipe.atualizarSegmentos');
    // A estrela do quadro de Segmentos. Admin + diretor (gate da Visão Diretor), checado
    // no controller: a rota vive na Equipe porque é lá que a pessoa é marcada.
    Route::patch('/equipe/segmentos/{segmento}/especialista', [EquipeController::class, 'definirEspecialista'])->name('equipe.segmentos.especialista');
    // Cadastro de segmentos. Admin + diretor, checado no controller.
    Route::post('/equipe/segmentos', [SegmentoController::class, 'store'])->name('equipe.segmentos.store');
    Route::put('/equipe/segmentos/{segmento}', [SegmentoController::class, 'update'])->name('equipe.segmentos.update');
    Route::delete('/equipe/segmentos/{segmento}', [SegmentoController::class, 'destroy'])->name('equipe.segmentos.destroy');
    Route::patch('/equipe/{usuario}', [EquipeController::class, 'update'])->name('equipe.update');
    Route::patch('/equipe/{usuario}/senha', [EquipeController::class, 'atualizarSenha'])->name('equipe.senha');
    Route::patch('/equipe/{usuario}/status', [EquipeController::class, 'toggleStatus'])->name('equipe.status');
    Route::delete('/equipe/{usuario}', [EquipeController::class, 'destroy'])->name('equipe.destroy');

    // Simular usuário: iniciar é admin-only (checado no controller); encerrar precisa
    // valer pro usuário SIMULADO, que normalmente não é admin — a autorização de lá é
    // "existe simulação nesta sessão".
    // `encerrar` precisa vir ANTES de `{usuario}`, senão a rota literal é capturada pelo
    // parâmetro e o model binding devolve 404 procurando um usuário chamado "encerrar".
    Route::post('/visao/alternar', [VisaoController::class, 'alternar'])->name('visao.alternar');

    Route::post('/simulacao/encerrar', [SimulacaoController::class, 'encerrar'])->name('simulacao.encerrar');
    Route::post('/simulacao/{usuario}', [SimulacaoController::class, 'iniciar'])->name('simulacao.iniciar');

    Route::get('/visao-gestor', [VisaoGestorController::class, 'index'])->name('visao-gestor.index');
    Route::get('/metas', [MetaController::class, 'index'])->name('metas.index');
    Route::post('/metas/exportar', [MetaController::class, 'exportar'])->name('metas.exportar');
    Route::patch('/metas', [MetaController::class, 'update'])->name('metas.update');

    // Atualizacao de dados do TOTVS. Admin-only checado no controller, como no
    // EtiquetaMateriaPrimaController e no CRUD do Catalogo de Facas.
    Route::get('/atualizacoes', [AtualizacaoDadosController::class, 'index'])->name('atualizacoes.index');
    Route::post('/atualizacoes', [AtualizacaoDadosController::class, 'disparar'])->name('atualizacoes.disparar');
    Route::post('/atualizacoes/leads', [AtualizacaoDadosController::class, 'importarLeads'])->name('atualizacoes.leads');
    Route::get('/atualizacoes/leads/{rodada}/{chave}', [AtualizacaoDadosController::class, 'detalheLeads'])->name('atualizacoes.leads.detalhe');

    // Log do SMTP. Admin-only checado no controller.
    Route::get('/emails', [EmailEnviadoController::class, 'index'])->name('emails.index');

    /*
     * Visão Diretor — admin + diretor. O gate vale para o GRUPO inteiro: página nova entra
     * aqui e já nasce protegida, sem depender de checagem no controller. Padrão da seção
     * em docs/visao-diretor.md.
     */
    Route::middleware([VisaoDiretorHabilitada::class, 'can:ver-visao-diretor'])->prefix('visao-diretor')->name('visao-diretor.')->group(function () {
        Route::get('/maiores-por-segmento', [MaioresPorSegmentoController::class, 'index'])->name('maiores.index');
        Route::get('/maiores-por-segmento/busca-vinculo', [MaioresPorSegmentoController::class, 'buscarVinculo'])->name('maiores.busca-vinculo');
        Route::post('/maiores-por-segmento/exportar', [MaioresPorSegmentoController::class, 'exportar'])->name('maiores.exportar');
        Route::post('/maiores-por-segmento/exportar-clientes', [MaioresPorSegmentoController::class, 'exportarClientes'])->name('maiores.exportar-clientes');
        Route::get('/maiores-por-segmento/contas/{conta}/clientes', [MaioresPorSegmentoController::class, 'clientes'])->name('maiores.clientes');
        Route::get('/maiores-por-segmento/contas/{conta}/observacoes', [MaioresPorSegmentoController::class, 'observacoes'])->name('maiores.observacoes');
        Route::post('/maiores-por-segmento/contas', [MaioresPorSegmentoController::class, 'store'])->name('maiores.store');
        Route::patch('/maiores-por-segmento/contas/{conta}', [MaioresPorSegmentoController::class, 'update'])->name('maiores.update');
        Route::post('/maiores-por-segmento/contas/{conta}/lead', [MaioresPorSegmentoController::class, 'gerarLead'])->name('maiores.gerar-lead');
        Route::delete('/maiores-por-segmento/contas/{conta}', [MaioresPorSegmentoController::class, 'destroy'])->name('maiores.destroy');
        Route::post('/maiores-por-segmento/sugestoes/{lead}/confirmar', [MaioresPorSegmentoController::class, 'confirmarSugestao'])->name('maiores.sugestao.confirmar');
        Route::post('/maiores-por-segmento/sugestoes/{lead}/recusar', [MaioresPorSegmentoController::class, 'recusarSugestao'])->name('maiores.sugestao.recusar');

        // Maiores redes do mercado (planilha da diretoria 2026). `busca` antes de `{rede}`.
        Route::get('/maiores-redes', [MaioresRedesController::class, 'index'])->name('redes.index');
        Route::get('/maiores-redes/busca', [MaioresRedesController::class, 'buscar'])->name('redes.busca');
        Route::post('/maiores-redes/exportar', [MaioresRedesController::class, 'exportar'])->name('redes.exportar');
        Route::get('/maiores-redes/{rede}/vinculos', [MaioresRedesController::class, 'vinculos'])->name('redes.vinculos');
        Route::post('/maiores-redes/{rede}/vinculos', [MaioresRedesController::class, 'vincular'])->name('redes.vincular');
        Route::delete('/maiores-redes/{rede}/vinculos', [MaioresRedesController::class, 'remover'])->name('redes.remover');
        Route::put('/maiores-redes/{rede}/cnpj', [MaioresRedesController::class, 'informarCnpj'])->middleware('throttle:30,1')->name('redes.cnpj');
    });
});

require __DIR__.'/auth.php';
