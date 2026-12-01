import { onBeforeUnmount, onMounted, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

/*
 * "Voltar" que devolve a lista do jeito que estava (filtros, página, aba E scroll).
 *
 * A lista guarda a própria URL a cada visita e a posição do scroll ao ser desmontada;
 * a página de detalhe monta o link de voltar a partir da URL e, no clique, marca que
 * é uma volta. Antes o link era `route('carteira.index')` puro, e quem estava na
 * página 4 dos inativos voltava para a página 1 sem filtro, no topo.
 *
 * ⚠️ O scroll só é reaplicado em VOLTA marcada pelo link. Entrar na lista pelo menu
 * continua abrindo no topo — reabrir no meio da página sem a pessoa ter pedido
 * parece defeito.
 *
 * ⚠️ O scroll é reaplicado no evento `navigate`, não no `onMounted`: o Inertia chama
 * `Scroll.reset()` DEPOIS de trocar o componente, então um scrollTo no mount seria
 * desfeito logo em seguida.
 *
 * sessionStorage (e não localStorage): vale por aba do navegador, então duas abas
 * com filtros diferentes não trocam o retorno uma da outra. Toda leitura e escrita
 * fica em try/catch — em janela anônima/bloqueada o acessor estoura, e um link de
 * voltar não pode derrubar a página por isso.
 */
const PREFIXO = 'retorno:';

function ler(chave) {
    try {
        return sessionStorage.getItem(PREFIXO + chave);
    } catch {
        return null;
    }
}

function gravar(chave, valor) {
    try {
        if (valor === null) {
            sessionStorage.removeItem(PREFIXO + chave);
        } else {
            sessionStorage.setItem(PREFIXO + chave, valor);
        }
    } catch {
        // sem armazenamento, o voltar cai na lista sem filtro e no topo
    }
}

export function useLembrarRetorno(chave) {
    const page = usePage();
    let removerOuvinte = null;

    watch(() => page.url, (url) => gravar(chave, url), { immediate: true });

    onMounted(() => {
        if (ler(`${chave}:voltando`) !== '1') {
            return;
        }
        gravar(`${chave}:voltando`, null);

        const y = Number(ler(`${chave}:scroll`)) || 0;
        if (y <= 0) {
            return;
        }

        removerOuvinte = router.on('navigate', () => {
            removerOuvinte?.();
            removerOuvinte = null;
            window.scrollTo(0, y);
        });
    });

    onBeforeUnmount(() => {
        removerOuvinte?.();
        gravar(`${chave}:scroll`, String(Math.round(window.scrollY)));
    });
}

export function urlDeRetorno(chave, padrao) {
    return ler(chave) || padrao;
}

/*
 * Chamar no clique do "Voltar". Recebe o evento para ignorar ctrl/cmd/clique do meio
 * (abre em outra aba): ali não há volta nesta aba, e a marca ficaria pendurada até a
 * próxima entrada pelo menu.
 */
export function marcarVolta(chave, evento = null) {
    if (evento && (evento.ctrlKey || evento.metaKey || evento.shiftKey || evento.button === 1)) {
        return;
    }
    gravar(`${chave}:voltando`, '1');
}
