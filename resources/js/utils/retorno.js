import { watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

/*
 * "Voltar" que devolve a lista do jeito que estava (filtros, página, aba).
 *
 * A lista guarda a própria URL a cada visita; a página de detalhe monta o link de
 * voltar a partir dela. Antes o link era `route('carteira.index')` puro, e quem
 * estava na página 4 dos inativos voltava para a página 1 sem filtro nenhum.
 *
 * sessionStorage (e não localStorage): vale por aba do navegador, então duas abas
 * com filtros diferentes não trocam o retorno uma da outra. Toda leitura e escrita
 * fica em try/catch — em janela anônima/bloqueada o acessor estoura, e um link de
 * voltar não pode derrubar a página por isso.
 */
const PREFIXO = 'retorno:';

export function useLembrarRetorno(chave) {
    const page = usePage();

    watch(() => page.url, (url) => {
        try {
            sessionStorage.setItem(PREFIXO + chave, url);
        } catch {
            // sem armazenamento, o voltar cai na lista sem filtro
        }
    }, { immediate: true });
}

export function urlDeRetorno(chave, padrao) {
    try {
        return sessionStorage.getItem(PREFIXO + chave) || padrao;
    } catch {
        return padrao;
    }
}
