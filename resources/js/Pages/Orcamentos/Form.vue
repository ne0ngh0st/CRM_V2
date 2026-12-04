<script setup>
import { formatarTelefone } from '@/utils/contato.js';
import { resumo as resumoOrcamento } from '@/utils/orcamento';
import { marcarVolta, urlDeRetorno } from '@/utils/retorno';
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import StatusPill from '@/Components/StatusPill.vue';
import OrcamentoSheet from '@/Components/Orcamentos/OrcamentoSheet.vue';
import DocPainel from '@/Components/Orcamentos/DocPainel.vue';
import DocLinha from '@/Components/Orcamentos/DocLinha.vue';
import ClienteBuscaBar from '@/Components/Orcamentos/ClienteBuscaBar.vue';
import ItensTabela from '@/Components/Orcamentos/ItensTabela.vue';
import CondicaoPagamentoSelect from '@/Components/Orcamentos/CondicaoPagamentoSelect.vue';
import {
    ROTULOS_STATUS_ORCAMENTO,
    TONS_STATUS_ORCAMENTO,
    ROTULOS_TIPO_PRODUTO_SERVICO,
    ROTULOS_TIPO_FRETE,
    ROTULOS_TIPO_VENDA,
} from '@/constants/orcamentos.js';

// Volta para a lista como estava (filtros e página), não para /orcamentos cru.
const voltarHref = urlDeRetorno('orcamentos', route('orcamentos.index'));

const props = defineProps({
    role: String,
    isAdmin: Boolean,
    orcamento: { type: Object, default: null },
    prefillCliente: { type: Object, default: null },
    copiaDe: { type: Object, default: null },
    materiasPrimas: { type: Array, default: () => [] },
    outrasInformacoesPadrao: Object,
    // Condições do Protheus (SE4), as mais usadas primeiro.
    condicoesPagamento: { type: Array, default: () => [] },
});

// Editar usa props.orcamento (PATCH); copiar usa props.copiaDe (POST, documento novo).
// Ambos têm a mesma estrutura de campos, só o modo de submissão muda.
const fonte = props.orcamento ?? props.copiaDe;

const usuario = usePage().props.auth.user;
const vendedor = {
    nome: usuario?.display_name || usuario?.name || '',
    telefone: usuario?.telefone || '',
    email: usuario?.email || '',
};
const emitidoEm = new Date().toLocaleDateString('pt-BR');

function itemVazio() {
    return {
        tipo_item: 'outro',
        cod_produto: '',
        descricao: '',
        quantidade: '1',
        valor_unitario: '',
        preco_tabela: '',
        calcula_ipi: true,
        // Vazio = herda o tipo de venda do orçamento.
        tipo_venda: '',
        etiqueta_calc: null,
        materia_prima_id: null,
    };
}

const form = useForm({
    cliente_nome: fonte?.clienteNome ?? props.prefillCliente?.nome ?? '',
    // Vínculo com o lead de origem, quando o orçamento nasce de um. É o que permite
    // responder "quantos orçamentos saíram deste lead?" e o que faz o funil avançar
    // sozinho para a etapa Orçamento — etapa que depende só de disciplina não é movida.
    lead_id: fonte?.leadId ?? props.prefillCliente?.leadId ?? null,
    cliente_id: fonte?.clienteId ?? props.prefillCliente?.clienteId ?? null,
    cliente_cnpj: fonte?.clienteCnpj ?? props.prefillCliente?.cnpj ?? '',
    // Endereço do CNPJ orçado (sugestão do Vagner, 10/09/2026). Ao reabrir um orçamento
    // antigo, `fonte` já traz o endereço atual do cliente resolvido pelo servidor — ver
    // Orcamento::enderecoDoDocumento().
    cliente_endereco: fonte?.clienteEndereco ?? props.prefillCliente?.endereco ?? '',
    cliente_municipio: fonte?.clienteMunicipio ?? props.prefillCliente?.municipio ?? '',
    cliente_estado: fonte?.clienteEstado ?? props.prefillCliente?.estado ?? '',
    cliente_cep: fonte?.clienteCep ?? props.prefillCliente?.cep ?? '',
    cliente_contato: fonte?.clienteContato ?? props.prefillCliente?.contato ?? '',
    // Código da condição no Protheus. Orçamento antigo chega com a SUGESTÃO do servidor
    // (o texto gravado reconhecido na lista) — ou vazio, se o texto não bate com nenhuma.
    condicao_pagamento_codigo: fonte?.condicaoPagamentoCodigo ?? '',
    tipo_frete: fonte?.tipoFrete ?? 'CIF',
    // Sem default, de propósito: consumo e revenda têm tributação diferente, e um valor
    // pré-marcado faria o vendedor passar reto. Orçamento antigo reabre em branco.
    tipo_venda: fonte?.tipoVenda ?? '',
    tipo_produto_servico: fonte?.tipoProdutoServico ?? 'produto',
    data_validade: fonte?.dataValidade ?? new Date(Date.now() + 5 * 86400000).toISOString().slice(0, 10),
    observacoes: fonte?.observacoes ?? '',
    variacao_producao_personalizado: fonte?.variacaoProducaoPersonalizado ?? props.outrasInformacoesPadrao.variacao_producao_personalizado,
    prazo_producao: fonte?.prazoProducao ?? props.outrasInformacoesPadrao.prazo_producao,
    garantia_imagem: fonte?.garantiaImagem ?? props.outrasInformacoesPadrao.garantia_imagem,
    texto_importante: fonte?.textoImportante ?? props.outrasInformacoesPadrao.texto_importante,
    itens: fonte?.itens?.length
        ? fonte.itens.map((i) => ({
            tipo_item: i.tipoItem,
            cod_produto: i.codProduto ?? '',
            descricao: i.descricao,
            quantidade: String(i.quantidade),
            valor_unitario: String(i.valorUnitario),
            preco_tabela: i.precoTabela !== null ? String(i.precoTabela) : '',
            calcula_ipi: i.calculaIpi,
            tipo_venda: i.tipoVenda ?? '',
            etiqueta_calc: i.etiquetaCalc ?? null,
            materia_prima_id: i.materiaPrimaId ?? null,
        }))
        : [itemVazio()],
});

// Código do cliente no TOTVS (código/loja). Só leitura: o servidor deriva do vínculo
// com `clientes`, então não vai no form — acompanha a escolha na busca.
const codigoTotvs = ref(fonte?.codigoTotvs ?? props.prefillCliente?.codigoTotvs ?? null);

function selecionarCliente(cliente) {
    // Os dois vínculos são mutuamente exclusivos: trocar de lead para cliente (ou o
    // contrário) tem que limpar o outro, senão o orçamento ficaria atribuído a alguém
    // que não é mais o do documento.
    form.lead_id = cliente.origem === 'lead' ? (cliente.leadId ?? null) : null;
    // ⚠️ Sem este vínculo o orçamento não vira pedido no Portal: o de-para do `clientId`
    // é por cod_cliente + loja, que só existem em `clientes`.
    form.cliente_id = cliente.origem === 'cliente' ? (cliente.clienteId ?? null) : null;
    codigoTotvs.value = cliente.origem === 'cliente' ? (cliente.codigoTotvs ?? null) : null;
    form.cliente_nome = cliente.nome ?? '';
    form.cliente_cnpj = cliente.cnpj ?? '';
    // ⚠️ Atribuir SEMPRE, inclusive vazio: trocar de cliente tem que limpar o endereço
    // do anterior. Um `?? form.cliente_endereco` deixaria o endereço velho na folha
    // debaixo do nome novo — e ninguém confere um campo que já está preenchido.
    form.cliente_endereco = cliente.endereco ?? '';
    form.cliente_municipio = cliente.municipio ?? '';
    form.cliente_estado = cliente.estado ?? '';
    form.cliente_cep = cliente.cep ?? '';
    form.cliente_contato = cliente.telefone ?? '';
}

// A matemática de IPI mora em utils/orcamento.js (espelho do OrcamentoCalculoService do
// PHP). Não reimplementar aqui: era exatamente a cópia divergente que fazia a tela e o
// PDF discordarem em centavos. Ver Regra de ouro nº 8.
const resumo = computed(() => resumoOrcamento(form.itens, form.tipo_produto_servico));

function salvar() {
    if (props.orcamento) {
        form.patch(route('orcamentos.update', props.orcamento.id));
    } else {
        form.post(route('orcamentos.store'));
    }
}
</script>

<template>
    <Head :title="orcamento ? 'Editar Orçamento' : 'Novo Orçamento'" />

    <AuthenticatedLayout>
        <div class="py-4">
            <div class="mx-auto flex w-full max-w-[1800px] flex-col gap-4 px-3 sm:px-4 lg:px-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <Link :href="voltarHref" @click="marcarVolta('orcamentos', $event)" class="inline-flex w-fit items-center gap-1.5 text-xs font-medium text-gray-500 hover:text-gray-700">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="h-3.5 w-3.5">
                            <polyline points="15,6 9,12 15,18" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                        Voltar aos orçamentos
                    </Link>

                    <div class="flex items-center gap-2">
                        <StatusPill v-if="orcamento" :tone="TONS_STATUS_ORCAMENTO[orcamento.statusGestor] ?? 'neutral'">
                            {{ ROTULOS_STATUS_ORCAMENTO[orcamento.statusGestor] ?? orcamento.statusGestor }}
                        </StatusPill>
                        <SecondaryButton
                            v-if="orcamento"
                            type="button"
                            title="Cria um orçamento novo com os mesmos dados, pronto pra editar"
                            @click="router.visit(route('orcamentos.novo', { copiar_de: orcamento.id }))"
                        >
                            Copiar
                        </SecondaryButton>
                        <SecondaryButton type="button" @click="marcarVolta('orcamentos'); router.visit(voltarHref)">Cancelar</SecondaryButton>
                        <PrimaryButton type="submit" form="form-orcamento" :disabled="form.processing" class="!bg-teal hover:!bg-teal/90">
                            {{ orcamento ? 'Salvar Alterações' : 'Criar Orçamento' }}
                        </PrimaryButton>
                    </div>
                </div>

                <!--
                    Resumo de erros do servidor, perto do botão que foi clicado.
                    Existe porque nem todo campo validado tem lugar na folha (tipo do item,
                    vínculo com cliente/lead, matéria-prima): quando a validação recusava
                    um desses, o salvamento falhava sem mensagem nenhuma e o botão
                    parecia não fazer nada. Lista TODOS os erros de propósito — manter uma
                    lista de "campos sem mensagem própria" seria mais uma cópia para
                    esquecer de atualizar.
                -->
                <div
                    v-if="form.hasErrors"
                    role="alert"
                    class="mx-auto w-full max-w-[1180px] border-l-2 border-red-500 bg-red-50 px-3 py-2 text-xs text-red-700"
                >
                    <p class="font-semibold">Não foi possível salvar o orçamento. Confira:</p>
                    <ul class="mt-1 list-disc pl-4">
                        <li v-for="(mensagem, campo) in form.errors" :key="campo">{{ mensagem }}</li>
                    </ul>
                </div>

                <!--
                    Nota de bastidor: fica FORA da folha de propósito. Tudo que está dentro
                    da folha é exatamente o que o cliente recebe; aprovação é assunto interno.
                -->
                <p class="mx-auto w-full max-w-[1180px] border-l-2 border-gray-300 bg-gray-50 px-3 py-1.5 text-[0.7rem] text-gray-500">
                    Uso interno: o nível de aprovação (nenhum / supervisor / diretor) é sempre recalculado pelo servidor
                    com base no desconto sem IPI, e não aparece no documento enviado ao cliente.
                </p>

                <form id="form-orcamento" @submit.prevent="salvar">
                    <OrcamentoSheet
                        :orcamento-id="orcamento?.id"
                        :emitido-em="emitidoEm"
                        :vendedor="vendedor"
                        :resumo="resumo"
                        :tipo-produto-servico="form.tipo_produto_servico"
                    >
                        <template #cliente-busca>
                            <ClienteBuscaBar @selecionar="selecionarCliente" />
                        </template>

                        <template #info-cliente>
                            <DocPainel titulo="Dados do cliente">
                                <DocLinha rotulo="Razão social">
                                    <input v-model="form.cliente_nome" type="text" required class="doc-campo" placeholder="Nome ou razão social" />
                                    <InputError :message="form.errors.cliente_nome" />
                                </DocLinha>
                                <DocLinha rotulo="CNPJ">
                                    <input v-model="form.cliente_cnpj" type="text" class="doc-campo" placeholder="00.000.000/0000-00" />
                                    <InputError :message="form.errors.cliente_cnpj" />
                                </DocLinha>
                                <DocLinha v-if="codigoTotvs" rotulo="Cód. cliente">
                                    <span class="doc-valor">{{ codigoTotvs }}</span>
                                </DocLinha>
                                <DocLinha rotulo="Endereço">
                                    <input v-model="form.cliente_endereco" type="text" class="doc-campo" placeholder="Logradouro e número" />
                                    <InputError :message="form.errors.cliente_endereco" />
                                </DocLinha>
                                <DocLinha rotulo="Município/UF">
                                    <div class="flex gap-1">
                                        <input v-model="form.cliente_municipio" type="text" class="doc-campo flex-1" placeholder="Município" />
                                        <input v-model="form.cliente_estado" type="text" maxlength="2" class="doc-campo w-12 uppercase" placeholder="UF" />
                                    </div>
                                    <InputError :message="form.errors.cliente_municipio" />
                                    <InputError :message="form.errors.cliente_estado" />
                                </DocLinha>
                                <DocLinha rotulo="CEP">
                                    <input v-model="form.cliente_cep" type="text" maxlength="10" class="doc-campo" placeholder="00000-000" />
                                    <InputError :message="form.errors.cliente_cep" />
                                </DocLinha>
                                <DocLinha rotulo="Contato">
                                    <input v-model="form.cliente_contato" type="text" class="doc-campo" placeholder="Telefone ou e-mail" />
                                    <InputError :message="form.errors.cliente_contato" />
                                </DocLinha>
                            </DocPainel>
                        </template>

                        <template #info-proposta>
                            <DocPainel titulo="Dados da proposta">
                                <DocLinha rotulo="Emissão">
                                    <span class="doc-valor">{{ emitidoEm }}</span>
                                </DocLinha>
                                <DocLinha rotulo="Validade">
                                    <input v-model="form.data_validade" type="date" class="doc-campo" />
                                    <InputError :message="form.errors.data_validade" />
                                </DocLinha>
                                <DocLinha rotulo="Forma de pagamento">
                                    <CondicaoPagamentoSelect
                                        v-model="form.condicao_pagamento_codigo"
                                        :opcoes="condicoesPagamento"
                                        input-class="doc-campo"
                                    />
                                    <!-- Orçamento antigo com texto que não bate com nenhuma condição: mostra o
                                         que estava escrito, para o vendedor achar o equivalente na lista. -->
                                    <p v-if="!form.condicao_pagamento_codigo && fonte?.formaPagamento" class="mt-0.5 text-[0.65rem] text-amber-dark">
                                        Antes: "{{ fonte.formaPagamento }}". Escolha a condição do Protheus equivalente.
                                    </p>
                                    <InputError :message="form.errors.condicao_pagamento_codigo" />
                                </DocLinha>
                                <DocLinha rotulo="Frete">
                                    <div class="flex flex-col gap-1">
                                        <label v-for="(rotulo, valor) in ROTULOS_TIPO_FRETE" :key="valor" class="flex items-center gap-1.5 text-[0.8rem]">
                                            <input v-model="form.tipo_frete" type="radio" :value="valor" class="border-gray-300 text-cyan focus:ring-cyan" />
                                            {{ rotulo }}
                                        </label>
                                    </div>
                                    <InputError :message="form.errors.tipo_frete" />
                                </DocLinha>
                                <DocLinha rotulo="Tipo de venda">
                                    <div class="flex flex-col gap-1">
                                        <label v-for="(rotulo, valor) in ROTULOS_TIPO_VENDA" :key="valor" class="flex items-center gap-1.5 text-[0.8rem]">
                                            <input v-model="form.tipo_venda" type="radio" :value="valor" class="border-gray-300 text-cyan focus:ring-cyan" />
                                            {{ rotulo }}
                                        </label>
                                    </div>
                                    <InputError :message="form.errors.tipo_venda" />
                                </DocLinha>
                                <DocLinha rotulo="Faturamento">
                                    <div class="flex flex-col gap-1">
                                        <label class="flex items-center gap-1.5 text-[0.8rem]">
                                            <input v-model="form.tipo_produto_servico" type="radio" value="produto" class="border-gray-300 text-cyan focus:ring-cyan" />
                                            {{ ROTULOS_TIPO_PRODUTO_SERVICO.produto }}
                                        </label>
                                        <label class="flex items-center gap-1.5 text-[0.8rem]">
                                            <input v-model="form.tipo_produto_servico" type="radio" value="servico" class="border-gray-300 text-cyan focus:ring-cyan" />
                                            {{ ROTULOS_TIPO_PRODUTO_SERVICO.servico }}
                                        </label>
                                    </div>
                                    <InputError :message="form.errors.tipo_produto_servico" />
                                </DocLinha>
                                <DocLinha rotulo="Vendedor">
                                    <span class="doc-valor">{{ vendedor.nome || '—' }}</span>
                                    <p v-if="vendedor.telefone || vendedor.email" class="text-[0.7rem] font-normal text-gray-500">
                                        {{ [formatarTelefone(vendedor.telefone), vendedor.email].filter(Boolean).join(' · ') }}
                                    </p>
                                </DocLinha>
                            </DocPainel>
                        </template>

                        <template #itens>
                            <ItensTabela
                                v-model="form.itens"
                                :tipo-produto-servico="form.tipo_produto_servico"
                                :tipo-venda="form.tipo_venda"
                                :is-admin="isAdmin"
                                :materias-primas="materiasPrimas"
                                :errors="form.errors"
                            />
                            <InputError :message="form.errors.itens" class="mt-1" />
                        </template>

                        <template #observacoes>
                            <textarea
                                v-model="form.observacoes"
                                rows="2"
                                class="doc-campo-bloco"
                                placeholder="Texto livre que sai impresso para o cliente. Em branco, a seção não aparece no PDF."
                            />
                        </template>

                        <template #condicoes>
                            <div class="space-y-2">
                                <div class="grid grid-cols-1 items-center gap-x-2 gap-y-1 sm:grid-cols-[34%_1fr]">
                                    <span class="doc-rotulo">Variação em produtos personalizados</span>
                                    <input v-model="form.variacao_producao_personalizado" type="text" class="doc-campo" />
                                </div>
                                <div class="grid grid-cols-1 items-center gap-x-2 gap-y-1 sm:grid-cols-[34%_1fr]">
                                    <span class="doc-rotulo">Prazo de produção</span>
                                    <input v-model="form.prazo_producao" type="text" class="doc-campo" />
                                </div>
                                <div class="grid grid-cols-1 items-center gap-x-2 gap-y-1 sm:grid-cols-[34%_1fr]">
                                    <span class="doc-rotulo">Garantia de imagem</span>
                                    <input v-model="form.garantia_imagem" type="text" class="doc-campo" />
                                </div>
                            </div>

                            <div class="mt-3 border border-amber/60 bg-amber/5 px-3 py-2">
                                <p class="text-[0.65rem] font-bold uppercase tracking-[0.08em] text-amber-dark">Importante</p>
                                <textarea v-model="form.texto_importante" rows="2" class="doc-campo-bloco mt-1 border-amber/40" />
                            </div>
                        </template>
                    </OrcamentoSheet>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
