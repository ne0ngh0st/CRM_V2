/*
 * Normalização de telefone e montagem dos links de contato.
 *
 * `normalizarTelefone` estava copiada, idêntica e linha a linha, em CarteiraTabela.vue
 * e LeadsTabela.vue — e agora seriam três telas (Regra de ouro nº 8).
 */

/** DDI do Brasil. Toda base do TOTVS é nacional; número já com DDI não é reprefixado. */
const DDI_BR = '55';

/** Só os dígitos, sem zeros à esquerda (a base tem "011", "0800" e afins). */
function digitos(telefone) {
    return String(telefone ?? '').replace(/\D/g, '').replace(/^0+/, '');
}

/**
 * Número no formato que o discador do Windows/celular espera: DDD + número, com o
 * zero de operadora na frente quando há DDD. Mantido igual ao que a Carteira e os
 * Leads já faziam — é o "puxa o ramal" herdado do legado.
 */
export function normalizarTelefone(telefone) {
    let numero = digitos(telefone);
    if (numero.length === 10 || numero.length === 11) {
        numero = `0${numero}`;
    }

    return numero;
}

/**
 * `true` quando dá pra montar um link de WhatsApp: o wa.me exige DDI + DDD + número.
 *
 * ⚠️ Número de 8 ou 9 dígitos (sem DDD) NÃO serve — o wa.me aceitaria a URL e abriria
 * o WhatsApp num número errado ou inexistente, sem erro nenhum. São ~5,6 mil clientes
 * da base nessa situação, então o botão fica desabilitado em vez de mentir.
 */
export function temWhatsapp(telefone) {
    const n = digitos(telefone);

    return n.length === 10 || n.length === 11 || (n.length >= 12 && n.startsWith(DDI_BR));
}

/** `https://wa.me/55DDDNUMERO` — abre o app no desktop e no celular. */
export function linkWhatsapp(telefone) {
    const n = digitos(telefone);

    return `https://wa.me/${n.startsWith(DDI_BR) && n.length >= 12 ? n : DDI_BR + n}`;
}

/** DDD da central telefônica da Autopel: número com ele é ligação LOCAL para o ramal. */
const DDD_LOCAL = '11';

/**
 * Número no formato que o RAMAL (MicroSIP, via `callto:`) disca: só dígitos, sem
 * parênteses, traço ou espaço, e o DDD de São Paulo sai — "(11) 3782-5633" vira
 * "37825633". Fora de SP vai DDD + número, sem o 0 na frente: "(19) 3333-4444"
 * vira "1933334444" (pedido do Tony, 2026-11-25).
 *
 * ⚠️ Só para o ramal. No celular (`tel:`) o aparelho pode estar em qualquer estado,
 * então lá o DDD continua indo sempre.
 */
export function numeroParaRamal(telefone) {
    let numero = digitos(telefone);
    if (numero.length >= 12 && numero.startsWith(DDI_BR)) {
        numero = numero.slice(DDI_BR.length);
    }
    if (numero.length === 10 || numero.length === 11) {
        return numero.startsWith(DDD_LOCAL) ? numero.slice(DDD_LOCAL.length) : numero;
    }

    return numero;
}

/** `tel:` no celular, `callto:` no desktop (é o que o discador da Autopel registra). */
export function linkTelefone(telefone) {
    const ehMobile = /Mobi|Android/i.test(navigator.userAgent);

    return ehMobile
        ? `tel:${normalizarTelefone(telefone)}`
        : `callto:${numeroParaRamal(telefone)}`;
}

/**
 * Telefone para EXIBIR: "DDD NÚMERO", só dígitos e um espaço — "11 37825633",
 * "21 998765432" (decisão do Tony, 2026-11-27). Sem DDD, só o número; 0800 fica
 * "0800 7771234".
 *
 * ⚠️ O que não se reconhece volta como veio (texto livre, ramal, número estrangeiro):
 * formatar errado é pior que não formatar. Campo com mais de um número separado por
 * "/", ";" ou "," tem cada um formatado.
 *
 * Espelho de `App\Support\Telefone::formatar()` (PDF e Excel) — mudou aqui, muda lá.
 */
export function formatarTelefone(telefone) {
    const original = String(telefone ?? '').trim();
    if (!original) return original;

    const partes = original.split(/\s*[\/;,|]\s*/);
    if (partes.length > 1) {
        return partes.map(formatarUm).join(' / ');
    }

    return formatarUm(original);
}

function formatarUm(texto) {
    const bruto = String(texto).replace(/\D/g, '');
    if (/^0?800\d{7}$/.test(bruto)) {
        return `0800 ${bruto.slice(-7)}`;
    }

    let n = bruto.replace(/^0+/, '');
    if (n.length >= 12 && n.startsWith(DDI_BR)) {
        n = n.slice(DDI_BR.length);
    }
    if (n.length === 10 || n.length === 11) {
        return `${n.slice(0, 2)} ${n.slice(2)}`;
    }
    if (n.length === 8 || n.length === 9) {
        return n;
    }

    return String(texto).trim();
}

export function linkEmail(email) {
    return `mailto:${String(email ?? '').trim()}`;
}
