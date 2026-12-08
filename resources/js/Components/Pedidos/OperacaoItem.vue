<script setup>
/**
 * Célula "Operação" na sub-tabela de itens: o tipo da TES (Venda, Bonificação, Remessa...)
 * e o código, com a finalidade do cadastro no tooltip. Item que não conta como venda sai
 * em cinza — é o mesmo cinza da célula de valor do pedido (ValorDoPedido.vue).
 */
defineProps({
    item: { type: Object, required: true },
});
</script>

<template>
    <span :class="item.contaVenda === false ? 'text-gray-400' : 'text-gray-600'" :title="item.operacaoDescricao || undefined">
        {{ item.operacao }}<span v-if="item.tes" class="text-gray-400"> · TES {{ item.tes }}</span>
    </span>
</template>
