<script setup>
/**
 * Célula "Valor" de um pedido, ciente da operação (TES).
 *
 * - Pedido de venda: o valor de VENDA (o que conta para a meta). Se ele leva junto uma
 *   bonificação ou remessa, uma linha de apoio diz quanto e o quê.
 * - Pedido sem item de venda (remessa, transferência...): o valor dessas operações, em
 *   cinza, com a pill dizendo o que é — para ninguém somar isso como venda de cabeça.
 *
 * O servidor manda tudo pronto (TipoOperacao::doPedido); aqui não há regra, só exibição.
 * Usado em /pedidos-abertos, /pedidos-emitidos e na ficha do cliente (Regra de ouro nº 8).
 */
import StatusPill from '@/Components/StatusPill.vue';

defineProps({
    pedido: { type: Object, required: true },
});

function formatBRL(valor) {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(valor);
}
</script>

<template>
    <span class="inline-flex flex-col items-center gap-0.5">
        <span :class="pedido.contaVenda === false ? 'text-gray-400' : 'font-medium text-gray-800'">
            {{ formatBRL(pedido.valorTotal) }}
        </span>
        <span v-if="pedido.operacoes?.length" class="flex flex-wrap justify-center gap-1">
            <StatusPill v-for="op in pedido.operacoes" :key="op" size="sm">{{ op }}</StatusPill>
        </span>
        <span
            v-if="pedido.contaVenda !== false && pedido.valorOutros > 0"
            class="text-[0.65rem] leading-3 text-gray-400"
            title="Itens que não contam como venda (bonificação, remessa...)"
        >
            + {{ formatBRL(pedido.valorOutros) }} fora da venda
        </span>
    </span>
</template>
