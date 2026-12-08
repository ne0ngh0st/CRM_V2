<script setup>
import { computed, reactive } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PageHero from '@/Components/PageHero.vue';
import DarkCard from '@/Components/DarkCard.vue';
import FiltrosDeVisao from '@/Components/FiltrosDeVisao.vue';
import FilterField from '@/Components/FilterField.vue';
import KpiTile from '@/Components/KpiTile.vue';
import Pagination from '@/Components/Pagination.vue';
import PedidosTabela from '@/Components/Pedidos/PedidosTabela.vue';
import ExportarExcelButton from '@/Components/ExportarExcelButton.vue';
import { contarFiltrosAtivos } from '@/utils/filtros';

const props = defineProps({
    role: String,
    pedidos: Object,
    kpis: Object,
    filtros: Object,
    opcoes: Object,
    visao: Object,
});

const filtros = reactive({
    busca: props.filtros.busca || '',
    situacao: props.filtros.situacao || 'todos',
    status: props.filtros.status || '',
    operacao: props.filtros.operacao || 'venda',
    data_inicio: props.filtros.data_inicio || '',
    data_fim: props.filtros.data_fim || '',
    ordenar: props.filtros.ordenar || 'previsao_asc',
    visao_diretor: props.visao.visaoDiretor || '', visao_supervisor: props.visao.visaoSupervisor || '',
    visao_vendedor: props.visao.visaoVendedor || '',
});

function aplicarFiltros() {
    router.get(route('pedidos.index'), { ...filtros }, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['pedidos', 'kpis', 'filtros', 'visao'],
    });
}

let timeoutBusca;
function onBuscaInput() {
    clearTimeout(timeoutBusca);
    timeoutBusca = setTimeout(aplicarFiltros, 300);
}

function limparFiltros() {
    Object.assign(filtros, {
        busca: '', situacao: 'todos', status: '', operacao: 'venda', data_inicio: '', data_fim: '',
        ordenar: 'previsao_asc', visao_diretor: '', visao_supervisor: '', visao_vendedor: '',
    });
    aplicarFiltros();
}

function formatBRL(valor) {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(valor);
}

/*
 * Uma lista de campos, dois consumidores: a contagem no botão "Filtros" do celular e o
 * aviso do Excel. `situacao` tem 'todos' como valor neutro, não string vazia.
 *
 * ⚠️ O badge conta só o que o botão ESCONDE — a busca fica visível ao lado dele. O aviso
 * do Excel responde outra pergunta ("o arquivo sai recortado?") e aí a busca conta.
 */
const filtrosAtivos = computed(() => contarFiltrosAtivos(filtros, [
    'status', ['operacao', 'venda'], 'data_inicio', 'data_fim',
    ['situacao', 'todos'], 'visao_diretor', 'visao_supervisor', 'visao_vendedor',
]));

const temFiltrosAtivos = computed(() => filtrosAtivos.value > 0 || filtros.busca !== '');
</script>

<template>
    <Head title="Pedidos em Aberto" />

    <AuthenticatedLayout>
        <div class="py-4">
            <div class="mx-auto flex w-full max-w-[1800px] flex-col gap-4 px-3 sm:px-4 lg:px-6">
                <PageHero title="Pedidos em Aberto" :filtros-ativos="filtrosAtivos">
                    <template #icon>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-full w-full">
                            <rect x="3" y="7" width="18" height="14" rx="1" />
                            <path d="M8 7V5a2 2 0 012-2h4a2 2 0 012 2v2" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                    </template>
                    <template #subtitle>
                        <!--
                            ⚠️ Não listar as etapas aqui. A frase anterior era "separação,
                            bloqueio, WMS ou liberados" — o enum inventado do mock, que
                            nunca existiu no TOTVS. Lista de valores no subtítulo envelhece
                            sozinha; quem mostra as etapas de verdade é o filtro ao lado,
                            alimentado pelo servidor.
                        -->
                        Pedidos ainda não faturados, com a etapa em que cada um está no TOTVS.
                    </template>
                    <template #meta>
                        <KpiTile :value="kpis.totalAberto" label="Em aberto" />
                        <KpiTile :value="kpis.atrasados" label="Atrasados" tone="danger" />
                        <KpiTile :value="kpis.vencendo" label="Vencendo 7d" tone="warn" />
                        <KpiTile :value="formatBRL(kpis.valorEmAberto)" label="Valor em aberto" compact />
                        <KpiTile :value="formatBRL(kpis.valorEmRisco)" label="Valor em risco" compact />
                    </template>
                    <!-- Busca e ordenação não colapsam no celular: abaixo de 640px a tabela
                         vira cartão e o `<thead>` não está lá, então este select é o único
                         acesso à ordenação. -->
                    <template #filtrosFixos>
                        <div class="flex w-full flex-col gap-1 sm:min-w-[200px] sm:max-w-[280px] sm:flex-1">
                            <label class="text-[0.68rem] font-semibold uppercase tracking-wide text-gray-500">Buscar</label>
                            <input
                                v-model="filtros.busca"
                                type="text"
                                placeholder="Nº pedido, cliente, CNPJ ou produto..."
                                class="min-h-11 w-full rounded border-gray-300 py-1.5 text-xs text-gray-700 focus:border-cyan focus:ring-cyan sm:min-h-0"
                                @input="onBuscaInput"
                            />
                        </div>

                        <FilterField label="Ordenar por" :model-value="filtros.ordenar" @update:model-value="(v) => { filtros.ordenar = v; aplicarFiltros(); }">
                            <option value="previsao_asc">Previsão · mais urgente</option>
                            <option value="previsao_desc">Previsão · mais distante</option>
                            <option value="valor_desc">Valor · maior primeiro</option>
                            <option value="valor_asc">Valor · menor primeiro</option>
                            <option value="data_pedido_desc">Data do pedido · mais recente</option>
                            <option value="data_pedido_asc">Data do pedido · mais antiga</option>
                        </FilterField>
                    </template>

                    <template #filtros>
                        <FilterField label="Situação" :model-value="filtros.situacao" @update:model-value="(v) => { filtros.situacao = v; aplicarFiltros(); }">
                            <option value="todos">Todos</option>
                            <option value="atrasado">Atrasado</option>
                            <option value="vencendo">Vencendo em 7 dias</option>
                            <option value="risco">Em risco (atrasado + vencendo)</option>
                            <option value="no_prazo">No prazo</option>
                        </FilterField>

                        <!--
                            As opções vêm do servidor já como { valor, rotulo }, e só as que
                            um pedido em aberto pode ter. Antes eram os 6 valores crus do
                            enum, dos quais 5 devolviam a tela vazia.
                        -->
                        <!--
                            Operação = tipo da TES. O padrão "Vendas" é o mesmo recorte do
                            Painel e do /metas; as outras opções mostram o que o 232 traz e
                            não conta como venda (bonificação, remessa, transferência...).
                            Opções e rótulos vêm do servidor (TipoOperacao::opcoesDoFiltro).
                        -->
                        <FilterField label="Operação" :model-value="filtros.operacao" @update:model-value="(v) => { filtros.operacao = v; aplicarFiltros(); }">
                            <option v-for="o in opcoes.operacoes" :key="o.valor" :value="o.valor">{{ o.rotulo }}</option>
                        </FilterField>

                        <FilterField label="Etapa no TOTVS" :model-value="filtros.status" @update:model-value="(v) => { filtros.status = v; aplicarFiltros(); }">
                            <option value="">Todas</option>
                            <option v-for="s in opcoes.status" :key="s.valor" :value="s.valor">{{ s.rotulo }}</option>
                        </FilterField>

                        <div class="flex flex-col gap-1 sm:min-w-[130px]">
                            <label class="text-[0.68rem] font-semibold uppercase tracking-wide text-gray-500">Pedido de</label>
                            <input
                                v-model="filtros.data_inicio"
                                type="date"
                                class="min-h-11 w-full rounded border-gray-300 py-1.5 text-xs text-gray-700 focus:border-cyan focus:ring-cyan sm:min-h-0"
                                @change="aplicarFiltros"
                            />
                        </div>

                        <div class="flex flex-col gap-1 sm:min-w-[130px]">
                            <label class="text-[0.68rem] font-semibold uppercase tracking-wide text-gray-500">Pedido até</label>
                            <input
                                v-model="filtros.data_fim"
                                type="date"
                                class="min-h-11 w-full rounded border-gray-300 py-1.5 text-xs text-gray-700 focus:border-cyan focus:ring-cyan sm:min-h-0"
                                @change="aplicarFiltros"
                            />
                        </div>

                        <FiltrosDeVisao :visao="visao" :filtros="filtros" @aplicar="aplicarFiltros" />

                        <button type="button" class="min-h-11 rounded border border-gray-300 px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-100 sm:min-h-0 sm:self-end" @click="limparFiltros">
                            Limpar filtros
                        </button>
                    </template>
                </PageHero>

                <DarkCard title="Pedidos em Aberto" :subtitle="`${kpis.totalAberto} pedido${kpis.totalAberto !== 1 ? 's' : ''} não faturado${kpis.totalAberto !== 1 ? 's' : ''}`">
                    <template #icon>
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-full w-full">
                            <line x1="4" y1="6" x2="20" y2="6" stroke-linecap="round" />
                            <line x1="4" y1="12" x2="20" y2="12" stroke-linecap="round" />
                            <line x1="4" y1="18" x2="20" y2="18" stroke-linecap="round" />
                        </svg>
                    </template>
                    <template #actions>
                        <ExportarExcelButton
                            rota="pedidos.exportar"
                            :filtros="filtros"
                            :tem-filtros-ativos="temFiltrosAtivos"
                        />
                    </template>

                    <PedidosTabela v-if="pedidos.data.length" :pedidos="pedidos.data" />
                    <p v-else class="text-sm text-gray-400">Nenhum pedido em aberto encontrado com os filtros atuais.</p>

                    <div class="mt-4">
                        <Pagination :meta="pedidos" :only="['pedidos']" />
                    </div>
                </DarkCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
