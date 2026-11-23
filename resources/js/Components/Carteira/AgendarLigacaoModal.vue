<script setup>
import { watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    cliente: { type: Object, default: null },
});

const emit = defineEmits(['close']);

const VAZIO = { data_agendamento: '', observacao: '' };

const form = useForm({ ...VAZIO });

// ⚠️ Não usar `form.reset()` aqui: depois de um envio com sucesso o Inertia grava os
// valores ENVIADOS como novos padrões do form, e o reset passaria a devolver a data e a
// observação do agendamento anterior. O modal abria preenchido para o próximo cliente e
// um "Agendar" sem conferir duplicava o agendamento. `defaults()` explícito zera de vez.
watch(
    () => props.show,
    (mostrando) => {
        if (mostrando) {
            form.defaults({ ...VAZIO });
            form.reset();
            form.clearErrors();
        }
    },
);

function fechar() {
    form.clearErrors();
    emit('close');
}

function salvar() {
    form.post(route('carteira.agendamento', props.cliente.id), {
        preserveScroll: true,
        onSuccess: () => fechar(),
    });
}
</script>

<template>
    <Modal :show="show" max-width="md" @close="fechar">
        <form v-if="cliente" class="p-6" @submit.prevent="salvar">
            <h2 class="text-lg font-semibold text-gray-800">Agendar ligação</h2>
            <p class="mt-1 text-sm text-gray-500">{{ cliente.razaoSocial }}</p>

            <div class="mt-4">
                <InputLabel for="data_agendamento" value="Data e hora *" />
                <TextInput
                    id="data_agendamento"
                    v-model="form.data_agendamento"
                    type="datetime-local"
                    class="mt-1 block w-full"
                    required
                    autofocus
                />
                <InputError :message="form.errors.data_agendamento" class="mt-1" />
            </div>

            <div class="mt-4">
                <InputLabel for="observacao_agendamento" value="Observação" />
                <textarea
                    id="observacao_agendamento"
                    v-model="form.observacao"
                    rows="3"
                    class="mt-1 block w-full rounded-md border-gray-300 text-sm focus:border-cyan focus:ring-cyan"
                />
                <InputError :message="form.errors.observacao" class="mt-1" />
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="fechar">Cancelar</SecondaryButton>
                <PrimaryButton type="submit" :disabled="form.processing">Agendar</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
