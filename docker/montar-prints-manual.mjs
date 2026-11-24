/**
 * Põe os prints com setas numeradas no manual de treinamento.
 *
 * Lê `docs/treinamento/prints/marcadores.json` (escrito por `docker/capturar-manual.mjs`)
 * e substitui, em `docs/treinamento/manual-crm-v2.html`, o que estiver entre
 * `<!--FIG:nome-->` e `<!--/FIG:nome-->` pela figura: o PNG, um SVG por cima com o
 * destaque, o número e a seta de cada elemento, e a legenda numerada embaixo.
 *
 * As setas ficam no HTML, não pintadas no PNG: corrigir uma legenda ou recapturar a tela
 * não exige refazer a outra metade.
 *
 * Uso: node docker/montar-prints-manual.mjs   (depois gerar o PDF, ver o manual)
 */

import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const PASTA = join(process.cwd(), 'docs', 'treinamento');
const MANUAL = join(PASTA, 'manual-crm-v2.html');
const marcadores = JSON.parse(readFileSync(join(PASTA, 'prints', 'marcadores.json'), 'utf8'));

/*
 * Legenda de cada print. A chave numérica é o `n` do alvo no script de captura: mudou a
 * ordem lá, muda aqui. `mm` é a largura com que a figura sai no PDF (o celular é estreito).
 */
const FIGURAS = {
    painel: {
        titulo: 'Painel (Início), visto por uma vendedora',
        itens: {
            1: 'Menu principal: cada item abre uma tela; os que têm seta abrem um submenu.',
            2: 'Performance Comercial: meta do mês × realizado, com abas Venda e Faturamento.',
            3: 'Evolução Comercial: mês a mês, ano atual × ano anterior.',
            4: 'Carteira por Segmento: clique num número para abrir a Carteira já filtrada.',
        },
    },
    evolucao: {
        titulo: 'Evolução Comercial',
        itens: {
            1: 'Alterna entre Venda (pedidos emitidos) e Faturamento (notas).',
            2: 'Aba Dia: o mês corrente dia a dia, com o acumulado.',
            3: 'Coluna Acumulado: o total do ano até ontem.',
        },
    },
    carteira: {
        titulo: 'Carteira de clientes',
        itens: {
            1: 'Filtros da lista: busca, estado, segmento, status, aderência e situação na Receita.',
            2: 'Os números do card filtram a lista. Clique de novo para tirar o filtro.',
            3: 'Cliente: razão social, CNPJ e, quando há, o número de filiais.',
            4: 'Botões de ação: detalhes, cartão CNPJ, ligar, WhatsApp, e-mail, visita, agendar, orçamento e observação.',
            5: 'Clique no cabeçalho da coluna para ordenar.',
            6: 'Gerar Excel com os filtros ativos.',
        },
    },
    ficha: {
        titulo: 'Ficha do cliente',
        itens: {
            1: 'Dados cadastrais (espelho do TOTVS) e o botão "Verificar cartão CNPJ".',
            2: 'Números do cliente: pedidos, volume total, ticket médio e última compra.',
            3: 'Histórico de pedidos: clique na linha para ver os itens.',
        },
    },
    orcamentos: {
        titulo: 'Lista de orçamentos',
        itens: {
            1: 'Funil de orçamentos: cada etapa mostra quantidade e valor, e filtra a lista ao clicar.',
            2: 'Novo orçamento.',
            3: 'Margem: aprovação interna do desconto (supervisor ou diretor).',
            4: 'Cliente: o aceite que o vendedor registra.',
            5: 'Ações: PDF, editar, copiar, resposta do cliente e transformar em pedido.',
        },
    },
    'orcamento-novo': {
        titulo: 'Novo orçamento',
        itens: {
            1: 'Busque o cliente por CNPJ ou razão social (clientes e leads).',
            2: 'Tipo de venda: consumo, revenda ou serviço (obrigatório).',
            3: 'Forma de pagamento: a lista oficial do Protheus (obrigatória).',
            4: 'Itens do orçamento: busque o produto por código ou descrição.',
        },
    },
    pedidos: {
        titulo: 'Pedidos em aberto',
        itens: {
            1: 'Valor em risco: pedidos atrasados ou vencendo em 7 dias.',
            2: 'Filtro pela etapa do pedido no TOTVS.',
            3: 'Clique na seta para ver os itens do pedido.',
        },
    },
    cadastros: {
        titulo: 'Cadastros',
        itens: {
            1: 'Quem cuida do cliente? Busca em toda a empresa antes de prospectar ou pedir cadastro.',
            2: 'Solicitação de bobina (vai ao PCP com a ficha em PDF).',
            3: 'Solicitação de etiqueta.',
            4: 'Cliente novo e lead manual.',
        },
    },
    celular: {
        titulo: 'Carteira no celular',
        mm: 42,
        lateral: true,
        itens: {
            1: 'Os filtros ficam recolhidos neste botão.',
            2: 'Os números do card também filtram no celular.',
            3: 'Mais: abre o resto do menu.',
        },
    },
    leads: {
        titulo: 'Leads em lista',
        itens: {
            1: 'Filtro pela etapa do funil.',
            2: 'Aba Funil: o mesmo conteúdo em quadro.',
            3: 'Ações do lead: cartão CNPJ, observação e excluir.',
        },
    },
    funil: {
        titulo: 'Funil de leads',
        itens: {
            1: 'Cada coluna é uma etapa, com a quantidade de leads.',
            2: 'Card do lead: dias parado na etapa e botões de mover, ganho e perdido.',
            3: 'Outros: o que chegou como lead e não é venda (SAC, licitação, currículo).',
        },
    },
    metas: {
        titulo: 'Metas (Visão Gestor)',
        itens: {
            1: 'Filtros de visão: Direção, Supervisão e período.',
            2: 'Abas Faturamento e Venda.',
            3: 'Falta vender: meta − faturado até ontem − pedidos em aberto que podem faturar no mês.',
        },
    },
    equipe: {
        titulo: 'Equipe (Visão Gestor)',
        itens: {
            1: 'Lista de usuários com perfil, códigos, supervisor e presença.',
            2: 'Ações por usuário: editar, trocar senha, simular e ativar/desativar.',
            3: 'Organograma gerado pelos códigos do TOTVS.',
        },
    },
};

const MM_PADRAO = 165;
const AMBAR = '#ff8f00';

function figura(nome, cfg) {
    const dado = marcadores[nome];
    if (! dado) throw new Error(`Sem captura para "${nome}" em marcadores.json.`);
    const { largura: W, altura: H } = dado;
    const mm = cfg.mm ?? MM_PADRAO;
    const k = W / mm; // px do print por mm de papel
    const R = 2.7 * k; // raio do número: ~5,4 mm de diâmetro no papel
    const traco = 0.55 * k;

    const partes = [];
    for (const m of dado.marcadores) {
        if (! m.achou || ! cfg.itens[m.n]) continue;
        if (m.y + m.h < 0 || m.y > H || m.x > W) { console.warn(`${nome}: alvo ${m.n} fora do print, sem seta.`); continue; }

        const pad = 0.8 * k;
        const r = { x: Math.max(1, m.x - pad), y: Math.max(1, m.y - pad) };
        r.w = Math.min(W - 1, m.x + m.w + pad) - r.x;
        r.h = Math.min(H - 1, m.y + m.h + pad) - r.y;
        const meioY = r.y + r.h / 2;
        const dist = 9 * k;

        // Número à esquerda; sem espaço, à direita; sem espaço dos dois lados, em cima.
        let cx, cy;
        // Rodapé (barra do celular): ao lado cairia em cima do vizinho; vai para cima.
        if (r.y + r.h > H * 0.88) { cx = r.x + r.w / 2; cy = r.y - dist; }
        else if (r.x - dist - R > 2) { cx = r.x - dist; cy = meioY; }
        else if (r.x + r.w + dist + R < W - 2) { cx = r.x + r.w + dist; cy = meioY; }
        else { cx = r.x + r.w / 2; cy = r.y - dist; }
        cy = Math.min(Math.max(cy, R + 2), H - R - 2);
        cx = Math.min(Math.max(cx, R + 2), W - R - 2);

        // A seta sai da borda do círculo e para no ponto mais próximo do destaque.
        const px = Math.min(Math.max(cx, r.x), r.x + r.w);
        const py = Math.min(Math.max(cy, r.y), r.y + r.h);
        const dx = px - cx, dy = py - cy, d = Math.hypot(dx, dy) || 1;
        const ux = dx / d, uy = dy / d;
        const x1 = cx + ux * R, y1 = cy + uy * R;
        const x2 = px - ux * traco * 2.5, y2 = py - uy * traco * 2.5;

        partes.push(
            `<rect x="${r.x.toFixed(1)}" y="${r.y.toFixed(1)}" width="${r.w.toFixed(1)}" height="${r.h.toFixed(1)}" rx="${(0.8 * k).toFixed(1)}" fill="none" stroke="${AMBAR}" stroke-width="${traco.toFixed(1)}"/>`,
            d > R + 2 ? `<line x1="${x1.toFixed(1)}" y1="${y1.toFixed(1)}" x2="${x2.toFixed(1)}" y2="${y2.toFixed(1)}" stroke="${AMBAR}" stroke-width="${traco.toFixed(1)}" marker-end="url(#seta-${nome})"/>` : '',
            `<circle cx="${cx.toFixed(1)}" cy="${cy.toFixed(1)}" r="${R.toFixed(1)}" fill="${AMBAR}" stroke="#fff" stroke-width="${(traco * 0.6).toFixed(1)}"/>`,
            `<text x="${cx.toFixed(1)}" y="${cy.toFixed(1)}" text-anchor="middle" dominant-baseline="central" font-family="Segoe UI, Arial, sans-serif" font-weight="700" font-size="${(R * 1.15).toFixed(1)}" fill="#fff">${m.n}</text>`,
        );
    }

    const defs = `<defs><marker id="seta-${nome}" viewBox="0 0 10 10" refX="6" refY="5" markerWidth="4" markerHeight="4" orient="auto-start-reverse"><path d="M0,0 L10,5 L0,10 z" fill="${AMBAR}"/></marker></defs>`;
    const legenda = Object.entries(cfg.itens)
        .filter(([n]) => dado.marcadores.some((m) => String(m.n) === n && m.achou))
        .map(([n, t]) => `<li><span class="num">${n}</span>${t}</li>`).join('');

    return `<figure class="print${cfg.lateral ? ' lateral' : ''}" style="${cfg.lateral ? `--larg:${mm}mm` : `max-width:${mm}mm`}">
  <div class="moldura"><img src="prints/${nome}.png" alt="${cfg.titulo}"><svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">${defs}${partes.join('')}</svg></div>
  <figcaption>${cfg.titulo}</figcaption>
  <ol class="legenda">${legenda}</ol>
</figure>`;
}

let html = readFileSync(MANUAL, 'utf8');
let usadas = 0;
for (const [nome, cfg] of Object.entries(FIGURAS)) {
    const re = new RegExp(`<!--FIG:${nome}-->[\\s\\S]*?<!--/FIG:${nome}-->`);
    if (! re.test(html)) { console.warn(`Sem lugar no manual para "${nome}" (<!--FIG:${nome}--><!--/FIG:${nome}-->).`); continue; }
    html = html.replace(re, `<!--FIG:${nome}-->\n${figura(nome, cfg)}\n<!--/FIG:${nome}-->`);
    usadas++;
}
writeFileSync(MANUAL, html);
console.log(`${usadas} figuras montadas no manual.`);
