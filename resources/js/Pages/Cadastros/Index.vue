<script setup>
import { formatarTelefone } from '@/utils/contato.js';
import { computed, reactive, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHero from '@/Components/PageHero.vue';
import DarkCard from '@/Components/DarkCard.vue';
import FilterField from '@/Components/FilterField.vue';
import Pagination from '@/Components/Pagination.vue';
import CadastroBobinaForm from '@/Components/Cadastros/CadastroBobinaForm.vue';
import CadastroBobinaTabela from '@/Components/Cadastros/CadastroBobinaTabela.vue';
import CadastroEtiquetaForm from '@/Components/Cadastros/CadastroEtiquetaForm.vue';
import CadastroEtiquetaTabela from '@/Components/Cadastros/CadastroEtiquetaTabela.vue';
import CadastroClienteForm from '@/Components/Cadastros/CadastroClienteForm.vue';
import QuemCuidaBusca from '@/Components/Cadastros/QuemCuidaBusca.vue';
import CadastroClienteTabela from '@/Components/Cadastros/CadastroClienteTabela.vue';
import CadastroLeadForm from '@/Components/Cadastros/CadastroLeadForm.vue';
import CadastroLeadTabela from '@/Components/Cadastros/CadastroLeadTabela.vue';
import CadastroDetalhesModal from '@/Components/Cadastros/CadastroDetalhesModal.vue';
import ExportarExcelButton from '@/Components/ExportarExcelButton.vue';
import ConfirmacaoModal from '@/Components/ConfirmacaoModal.vue';
import { useConfirmacao } from '@/composables/useConfirmacao.js';
import { contarFiltrosAtivos } from '@/utils/filtros.js';

const props = defineProps({
    role: String,
    aba: { type: String, default: 'clientes' },
    subAbaClientes: { type: String, default: 'cliente' },
    bobinas: Object,
    etiquetas: Object,
    clientesFila: Object,
    leads: Object,
    filtros: Object,
    opcoes: Object,
    meta: Object,
    // Supervisor e assistente: em nome de quem pedir (SolicitanteDaEquipe). Vazio para os demais.
    solicitantes: { type: Array, default: () => [] },
    flashEnvio: { type: Object, default: null },
});

const filtros = reactive({
    busca: props.filtros.busca || '',
    status: props.filtros.status || '',
});

// Em nome de quem as solicitações desta tela saem. Começa em quem está logado.
const emNomeDe = ref(props.meta?.userId ?? null);
const nomeDoSolicitante = computed(() => {
    const escolhido = props.solicitantes.find((s) => s.id === emNomeDe.value);
    return escolhido ? escolhido.nome : null;
});

const envioLocal = ref(props.flashEnvio);
watch(() => props.flashEnvio, (v) => { envioLocal.value = v; });

const prefillBobina = ref(null);
const prefillEtiqueta = ref(null);
const prefillCliente = ref(null);
const detalhes = reactive({ show: false, titulo: '', campos: [] });

const abas = [
    { id: 'clientes', label: 'Clientes / Leads' },
    { id: 'bobinas', label: 'Bobinas' },
    { id: 'etiquetas', label: 'Etiquetas' },
];

const statusOpcoes = computed(() => {
    if (props.aba === 'clientes' && props.subAbaClientes === 'cliente') {
        return [
            { value: 'pendente', label: 'Pendente' },
            { value: 'em_analise', label: 'Em análise' },
            { value: 'processado', label: 'Processado' },
            { value: 'rejeitado', label: 'Rejeitado' },
        ];
    }
    if (props.aba === 'clientes' && props.subAbaClientes === 'lead') {
        return [{ value: 'ativo', label: 'Ativo' }];
    }
    return [
        { value: 'pendente', label: 'Pendente' },
        { value: 'enviado', label: 'Enviado' },
    ];
});

const filtrosAtivos = computed(() => contarFiltrosAtivos(filtros, ['status']));

const temFiltrosAtivos = computed(() => filtrosAtivos.value > 0 || filtros.busca !== '');

function filtrosExport(recurso) {
    return { busca: filtros.busca, status: filtros.status, recurso };
}

function paramsBase(extra = {}) {
    return {
        aba: props.aba,
        sub: props.subAbaClientes,
        busca: filtros.busca,
        status: filtros.status,
        ...extra,
    };
}

function navegar(extra = {}, only = null) {
    router.get(route('cadastros.index'), paramsBase(extra), {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: only || ['bobinas', 'etiquetas', 'clientesFila', 'leads', 'filtros', 'aba', 'subAbaClientes', 'flashEnvio'],
    });
}

function trocarAba(aba) {
    filtros.status = '';
    navegar({ aba, sub: aba === 'clientes' ? props.subAbaClientes : undefined });
}

function trocarSub(sub) {
    filtros.status = '';
    navegar({ aba: 'clientes', sub });
}

let timeoutBusca;
function onBuscaInput() {
    clearTimeout(timeoutBusca);
    timeoutBusca = setTimeout(() => navegar(), 300);
}

function limparFiltros() {
    filtros.busca = '';
    filtros.status = '';
    navegar();
}

function abrirDetalhes(titulo, item, mapa) {
    detalhes.titulo = titulo;
    detalhes.campos = mapa.map(([label, key]) => ({ label, value: key === 'telefone' ? formatarTelefone(item[key]) : item[key] }));
    detalhes.show = true;
}

const { confirmacao, confirmar, aoConfirmar, aoCancelar } = useConfirmacao();

async function excluir(routeName, id, rotulo) {
    const ok = await confirmar({
        titulo: `Excluir ${rotulo}`,
        mensagem: `Excluir esta ${rotulo} da lista?`,
        detalhe: 'A solicitação some daqui. Se ela já foi enviada por e-mail, o setor continua com a mensagem.',
        rotuloConfirmar: 'Excluir',
        tom: 'danger',
    });
    if (!ok) return;

    router.delete(route(routeName, id), { preserveScroll: true });
}

function enviarBobina(item) {
    router.post(route('cadastros.bobinas.enviar', item.id), {}, { preserveScroll: true });
}

function enviarEtiqueta(item) {
    router.post(route('cadastros.etiquetas.enviar', item.id), {}, { preserveScroll: true });
}

const tabBtn = (ativo) =>
    ativo
        ? 'border-cyan bg-white text-gray-900'
        : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-700';
</script>

<template>
    <Head title="Cadastros" />

    <AuthenticatedLayout>
        <div class="py-4">
            <div class="mx-auto flex w-full max-w-[1800px] flex-col gap-4 px-3 sm:px-4 lg:px-6">
                <PageHero title="Cadastros" :filtros-ativos="filtrosAtivos">
                    <template #icon>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-full w-full">
                            <path d="M9 12h6M9 16h6M7 4h7l5 5v11a1 1 0 01-1 1H7a1 1 0 01-1-1V5a1 1 0 011-1z" stroke-linejoin="round" />
                        </svg>
                    </template>
                    <template #subtitle>
                        Cliente, lead, bobina e etiqueta — tudo numa página. Solicitações 1:1 com o legado.
                    </template>
                    <template #filtrosFixos>
                        <div class="flex w-full flex-col gap-1 sm:min-w-[200px] sm:max-w-[280px] sm:flex-1">
                            <label class="text-[0.68rem] font-semibold uppercase tracking-wide text-gray-500">Buscar</label>
                            <input
                                v-model="filtros.busca"
                                type="text"
                                placeholder="Buscar nas solicitações..."
                                class="min-h-11 w-full rounded border-gray-300 py-1.5 text-xs text-gray-700 focus:border-cyan focus:ring-cyan sm:min-h-0"
                                @input="onBuscaInput"
                            />
                        </div>
                    </template>
                    <template #filtros>
                        <FilterField label="Status" :model-value="filtros.status" @update:model-value="(v) => { filtros.status = v; navegar(); }">
                            <option value="">Todos</option>
                            <option v-for="s in statusOpcoes" :key="s.value" :value="s.value">{{ s.label }}</option>
                        </FilterField>
                        <button type="button" class="min-h-11 rounded border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-100 sm:min-h-0 sm:self-end" @click="limparFiltros">
                            Limpar filtros
                        </button>
                    </template>
                </PageHero>

                <div v-if="envioLocal" class="flex items-start justify-between gap-3 rounded border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-900">
                    <p>{{ envioLocal.mensagem }}</p>
                    <button type="button" class="shrink-0 font-medium text-emerald-700 hover:text-emerald-900" @click="envioLocal = null">
                        Fechar
                    </button>
                </div>

                <!--
                    Nível de PÁGINA, logo abaixo da barra de filtros e acima das abas: a
                    pergunta "esse cliente já existe e é de quem?" precede qualquer
                    solicitação, inclusive bobina e etiqueta — não é passo do formulário de
                    cliente, onde ficava até 2026-09-04.
                -->
                <QuemCuidaBusca />

                <!--
                    Supervisor e assistente pedem cadastro pelos vendedores da equipe. A
                    solicitação nasce no nome do vendedor escolhido (é ele quem recebe a
                    cópia do e-mail); vale para as quatro fichas abaixo.
                -->
                <div v-if="solicitantes.length > 1" class="flex flex-wrap items-center gap-2 rounded border border-gray-300 bg-white px-3 py-2">
                    <label for="em-nome-de" class="text-[0.65rem] font-semibold uppercase tracking-wide text-gray-500">Solicitar em nome de</label>
                    <select id="em-nome-de" v-model="emNomeDe" class="rounded border-gray-300 py-1.5 text-xs focus:border-cyan focus:ring-cyan">
                        <option v-for="s in solicitantes" :key="s.id" :value="s.id">{{ s.nome }}{{ s.eu ? ' (eu)' : '' }}</option>
                    </select>
                </div>

                <div class="flex flex-wrap gap-1 border-b border-gray-300">
                    <button
                        v-for="tab in abas"
                        :key="tab.id"
                        type="button"
                        class="-mb-px border-b-2 px-4 py-2 text-sm font-medium transition"
                        :class="tabBtn(aba === tab.id)"
                        @click="trocarAba(tab.id)"
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <!-- CLIENTES -->
                <template v-if="aba === 'clientes'">
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            class="rounded border px-3 py-1.5 text-xs font-medium"
                            :class="subAbaClientes === 'cliente' ? 'border-cyan bg-cyan/10 text-gray-900' : 'border-gray-300 text-gray-600'"
                            @click="trocarSub('cliente')"
                        >
                            Cadastro de cliente
                        </button>
                        <button
                            type="button"
                            class="rounded border px-3 py-1.5 text-xs font-medium"
                            :class="subAbaClientes === 'lead' ? 'border-cyan bg-cyan/10 text-gray-900' : 'border-gray-300 text-gray-600'"
                            @click="trocarSub('lead')"
                        >
                            Lead manual
                        </button>
                    </div>

                    <template v-if="subAbaClientes === 'cliente'">
                        <CadastroClienteForm :opcoes="opcoes" :prefill="prefillCliente" :em-nome-de="emNomeDe" />
                        <DarkCard title="Solicitações de cliente" :subtitle="`${clientesFila.total} registro${clientesFila.total !== 1 ? 's' : ''}`">
                            <template #icon>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-full w-full"><line x1="4" y1="6" x2="20" y2="6" stroke-linecap="round"/><line x1="4" y1="12" x2="20" y2="12" stroke-linecap="round"/><line x1="4" y1="18" x2="20" y2="18" stroke-linecap="round"/></svg>
                            </template>
                            <template #actions>
                                <ExportarExcelButton
                                    rota="cadastros.exportar"
                                    :filtros="filtrosExport('cliente')"
                                    :tem-filtros-ativos="temFiltrosAtivos"
                                />
                            </template>
                            <CadastroClienteTabela
                                v-if="clientesFila.data.length"
                                :clientes="clientesFila.data"
                                @detalhes="(i) => abrirDetalhes('Cliente #' + i.id, i, [['CNPJ','cnpjFaturamento'],['Razão','razaoSocial'],['Fantasia','nomeFantasia'],['Segmento','segmentoAtuacao'],['UF','estado'],['Telefone','telefone'],['E-mail','email'],['Status','status'],['Solicitante','nomeSolicitante'],['Obs.','observacoes']])"
                                @copiar="(i) => { prefillCliente = { ...i.copia }; window.scrollTo({ top: 0, behavior: 'smooth' }); }"
                                @excluir="(i) => excluir('cadastros.clientes.destroy', i.id, 'solicitação de cliente')"
                            />
                            <p v-else class="text-sm text-gray-400">Nenhuma solicitação de cliente.</p>
                            <div class="mt-4"><Pagination :meta="clientesFila" :only="['clientesFila']" /></div>
                        </DarkCard>
                    </template>

                    <template v-else>
                        <CadastroLeadForm :em-nome-de="emNomeDe" />
                        <DarkCard title="Leads manuais" :subtitle="`${leads.total} lead${leads.total !== 1 ? 's' : ''}`">
                            <template #icon>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-full w-full"><line x1="4" y1="6" x2="20" y2="6" stroke-linecap="round"/><line x1="4" y1="12" x2="20" y2="12" stroke-linecap="round"/><line x1="4" y1="18" x2="20" y2="18" stroke-linecap="round"/></svg>
                            </template>
                            <template #actions>
                                <ExportarExcelButton
                                    rota="cadastros.exportar"
                                    :filtros="filtrosExport('lead')"
                                    :tem-filtros-ativos="temFiltrosAtivos"
                                />
                            </template>
                            <CadastroLeadTabela
                                v-if="leads.data.length"
                                :leads="leads.data"
                                @excluir="(i) => excluir('cadastros.leads.destroy', i.id, 'solicitação de lead')"
                            />
                            <p v-else class="text-sm text-gray-400">Nenhum lead manual.</p>
                            <div class="mt-4"><Pagination :meta="leads" :only="['leads']" /></div>
                        </DarkCard>
                    </template>
                </template>

                <!-- BOBINAS -->
                <template v-else-if="aba === 'bobinas'">
                    <CadastroBobinaForm :prefill="prefillBobina" :meta="meta" :em-nome-de="emNomeDe" :solicitante-nome="nomeDoSolicitante" />
                    <DarkCard title="Solicitações de bobinas" :subtitle="`${bobinas.total} registro${bobinas.total !== 1 ? 's' : ''}`">
                        <template #icon>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-full w-full"><line x1="4" y1="6" x2="20" y2="6" stroke-linecap="round"/><line x1="4" y1="12" x2="20" y2="12" stroke-linecap="round"/><line x1="4" y1="18" x2="20" y2="18" stroke-linecap="round"/></svg>
                        </template>
                        <template #actions>
                            <ExportarExcelButton
                                rota="cadastros.exportar"
                                :filtros="filtrosExport('bobina')"
                                :tem-filtros-ativos="temFiltrosAtivos"
                            />
                        </template>
                        <CadastroBobinaTabela
                            v-if="bobinas.data.length"
                            :bobinas="bobinas.data"
                            @copiar="(i) => { prefillBobina = { ...i }; window.scrollTo({ top: 0, behavior: 'smooth' }); }"
                            @enviar="enviarBobina"
                            @excluir="(i) => excluir('cadastros.bobinas.destroy', i.id, 'solicitação de bobina')"
                            @detalhes="(i) => abrirDetalhes('Bobina #' + i.id, i, [['Título','tituloPadronizado'],['Nomenclatura','nomenclatura'],['Papel','papel'],['Largura','largura'],['Metragem','metragem'],['Status','status'],['Obs.','observacoes']])"
                        />
                        <p v-else class="text-sm text-gray-400">Nenhuma solicitação de bobina.</p>
                        <div class="mt-4"><Pagination :meta="bobinas" :only="['bobinas']" /></div>
                    </DarkCard>
                </template>

                <!-- ETIQUETAS -->
                <template v-else>
                    <CadastroEtiquetaForm :prefill="prefillEtiqueta" :meta="meta" :opcoes="opcoes.etiquetas" :em-nome-de="emNomeDe" :solicitante-nome="nomeDoSolicitante" />
                    <DarkCard title="Solicitações de etiquetas" :subtitle="`${etiquetas.total} registro${etiquetas.total !== 1 ? 's' : ''}`">
                        <template #icon>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-full w-full"><line x1="4" y1="6" x2="20" y2="6" stroke-linecap="round"/><line x1="4" y1="12" x2="20" y2="12" stroke-linecap="round"/><line x1="4" y1="18" x2="20" y2="18" stroke-linecap="round"/></svg>
                        </template>
                        <template #actions>
                            <ExportarExcelButton
                                rota="cadastros.exportar"
                                :filtros="filtrosExport('etiqueta')"
                                :tem-filtros-ativos="temFiltrosAtivos"
                            />
                        </template>
                        <CadastroEtiquetaTabela
                            v-if="etiquetas.data.length"
                            :etiquetas="etiquetas.data"
                            @copiar="(i) => { prefillEtiqueta = { ...i }; window.scrollTo({ top: 0, behavior: 'smooth' }); }"
                            @enviar="enviarEtiqueta"
                            @excluir="(i) => excluir('cadastros.etiquetas.destroy', i.id, 'solicitação de etiqueta')"
                            @detalhes="(i) => abrirDetalhes('Etiqueta #' + i.id, i, [['Título','tituloPadronizado'],['Nomenclatura','nomenclatura'],['Medidas','medidas'],['Adesivo','tipoAdesivo'],['Saída','saidaRolo'],['Status','status'],['Obs.','observacoes']])"
                        />
                        <p v-else class="text-sm text-gray-400">Nenhuma solicitação de etiqueta.</p>
                        <div class="mt-4"><Pagination :meta="etiquetas" :only="['etiquetas']" /></div>
                    </DarkCard>
                </template>
            </div>
        </div>

        <CadastroDetalhesModal
            :show="detalhes.show"
            :titulo="detalhes.titulo"
            :campos="detalhes.campos"
            @close="detalhes.show = false"
        />

        <ConfirmacaoModal v-bind="confirmacao" @confirmar="aoConfirmar" @close="aoCancelar" />
    </AuthenticatedLayout>
</template>
