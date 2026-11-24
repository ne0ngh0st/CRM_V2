/**
 * Captura os prints do manual de treinamento (docs/treinamento/manual-crm-v2.html).
 *
 * Abre o CRM local num Edge/Chrome headless (CDP direto, sem dependência — mesmo
 * esquema do `docker/medir-mobile.mjs`), entra como admin, simula uma vendedora para as
 * telas de vendedor e volta ao admin para as telas de gestão.
 *
 * ⚠️ OS DADOS DE CLIENTE SÃO TROCADOS ANTES DE CADA PRINT (decisão do Tony, 2026-11-13):
 * razão social, CNPJ, telefone e e-mail viram dados fictícios, direto no DOM. O banco não
 * é tocado. Nomes de funcionário (vendedor, supervisor) ficam, e a lista deles vem de
 * `FUNCIONARIOS` (JSON com os nomes dos usuários), para não virarem nome de empresa.
 *
 * Saída: um PNG por tela em docs/treinamento/prints/ e `marcadores.json` com a posição
 * de cada elemento apontado. Quem desenha as setas é `docker/montar-prints-manual.mjs`.
 *
 * Uso (com o stack de pé: `docker compose up -d mysql redis app vite`):
 *   FUNCIONARIOS=caminho/funcionarios.json node docker/capturar-manual.mjs
 *   ... node docker/capturar-manual.mjs carteira,leads    # só algumas telas
 */

import { spawn } from 'node:child_process';
import { existsSync, rmSync, mkdtempSync, mkdirSync, writeFileSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const BASE = process.env.MEDIR_BASE_URL ?? 'http://localhost:8000';
const EMAIL = process.env.MEDIR_EMAIL ?? 'antonio.barbosa@autopel.com';
const SENHA = process.env.MEDIR_SENHA ?? 'homolog123';
const VENDEDORA_ID = process.env.VENDEDORA_ID ?? '90';
const CLIENTE_ID = process.env.CLIENTE_ID ?? '52596';
const FUNCIONARIOS = process.env.FUNCIONARIOS
    ? JSON.parse(readFileSync(process.env.FUNCIONARIOS, 'utf8'))
    : [];
const SO = process.argv[2] ? process.argv[2].split(',') : null;

const PASTA = join(process.cwd(), 'docs', 'treinamento', 'prints');
const ESCALA = 2;

/*
 * As telas. `como`: vendedora (simulação) ou admin. `alvos` são os elementos apontados
 * por seta: `sel` (seletor CSS) ou `texto` (o menor elemento visível com esse texto
 * exato; `contem: true` aceita o texto começando assim). `n` é o número da legenda.
 */
const TELAS = [
    {
        nome: 'painel', como: 'vendedora', rota: '/dashboard', largura: 1440, altura: 1000,
        alvos: [
            { n: 1, texto: 'Início', sel: 'nav a' },
            { n: 2, texto: 'Performance Comercial' },
            { n: 3, texto: 'Evolução Comercial' },
            { n: 4, texto: 'Carteira por Segmento' },
        ],
    },
    {
        nome: 'evolucao', como: 'vendedora', rota: '/dashboard', largura: 1440, altura: 700, rolarAte: 'Evolução Comercial',
        alvos: [
            { n: 1, texto: 'Venda', sel: 'button' },
            { n: 2, texto: 'Dia', sel: 'button' },
            { n: 3, texto: 'Acumulado', contem: true, sel: 'th, td' },
        ],
    },
    {
        nome: 'carteira', como: 'vendedora', rota: '/carteira', largura: 1700, altura: 1250,
        alvos: [
            { n: 1, texto: 'Status', sel: 'label' },
            { n: 2, texto: 'A trabalhar', sel: 'p, span, button, div' },
            { n: 3, sel: '.tbl tbody tr:first-child .tbl-main' },
            { n: 4, sel: '.tbl tbody tr:nth-child(2) .tbl-acoes' },
            { n: 5, texto: 'Última compra', sel: 'th, th *' },
            { n: 6, sel: 'button[title*="Excel"], button[aria-label*="Excel"]' },
        ],
    },
    {
        nome: 'ficha', como: 'vendedora', rota: `/carteira/${CLIENTE_ID}/detalhes`, largura: 1440, altura: 1050,
        alvos: [
            { n: 1, texto: 'Dados cadastrais' },
            { n: 2, texto: 'Volume total' },
            { n: 3, texto: 'Histórico de pedidos' },
        ],
    },
    {
        nome: 'orcamentos', como: 'vendedora', rota: '/orcamentos', largura: 1440, altura: 1000,
        alvos: [
            { n: 1, texto: 'Aguardando margem', contem: true },
            { n: 2, texto: '+ Novo Orçamento', sel: 'a, button' },
            { n: 3, texto: 'Margem', sel: 'th, th *' },
            { n: 4, texto: 'Cliente', sel: 'th, th *' },
            { n: 5, sel: '.tbl tbody tr:first-child .tbl-acoes' },
        ],
    },
    {
        nome: 'orcamento-novo', como: 'vendedora', rota: '/orcamentos/novo', largura: 1440, altura: 1250,
        alvos: [
            { n: 1, sel: 'input[placeholder^="Buscar cliente"]' },
            { n: 2, texto: 'Tipo de venda', contem: true },
            { n: 3, texto: 'Forma de pagamento', contem: true },
            { n: 4, texto: 'Itens do orçamento', contem: true },
        ],
    },
    {
        nome: 'pedidos', como: 'vendedora', rota: '/pedidos-abertos', largura: 1440, altura: 1000,
        alvos: [
            { n: 1, texto: 'Valor em risco' },
            { n: 2, texto: 'Etapa no TOTVS', sel: 'label' },
            { n: 3, sel: '.tbl tbody tr:first-child td:first-child' },
        ],
    },
    {
        nome: 'cadastros', como: 'vendedora', rota: '/cadastros', largura: 1440, altura: 1000,
        alvos: [
            { n: 1, texto: 'Quem cuida do cliente?' },
            { n: 2, texto: 'Bobinas', contem: true, sel: 'button, a' },
            { n: 3, texto: 'Etiquetas', contem: true, sel: 'button, a' },
            { n: 4, texto: 'Cliente', contem: true, sel: 'button, a' },
        ],
    },
    {
        nome: 'celular', como: 'vendedora', rota: '/carteira', largura: 390, altura: 680, celular: true,
        alvos: [
            { n: 1, texto: 'Filtros', contem: true, sel: 'button' },
            { n: 2, texto: 'A trabalhar', sel: 'p, span, div' },
            { n: 3, texto: 'Mais', sel: 'nav button, nav a' },
        ],
    },
    {
        nome: 'leads', como: 'admin', rota: '/leads', largura: 1440, altura: 900,
        alvos: [
            { n: 1, texto: 'Etapa', sel: 'label' },
            { n: 2, texto: 'Funil', sel: 'button, a' },
            { n: 3, sel: '.tbl tbody tr:first-child .tbl-acoes' },
        ],
    },
    {
        nome: 'funil', como: 'admin', rota: '/leads', largura: 1440, altura: 1000, clicar: 'Funil',
        alvos: [
            { n: 1, texto: 'Novo', sel: 'h3, h4, p, span' },
            { n: 2, sel: '[title][class*="truncate"]' },
            { n: 3, texto: 'Outros', contem: true, sel: 'h3, h4, p, span' },
        ],
    },
    {
        nome: 'metas', como: 'admin', rota: '/metas', largura: 1440, altura: 1000,
        alvos: [
            { n: 1, texto: 'Direção', sel: 'label' },
            { n: 2, texto: 'Faturamento', sel: 'button' },
            { n: 3, texto: 'Falta vender', contem: true, sel: 'th, th *' },
        ],
    },
    {
        nome: 'equipe', como: 'admin', rota: '/equipe', largura: 1440, altura: 1000,
        alvos: [
            { n: 1, texto: 'Lista de Usuários' },
            { n: 2, sel: '.tbl tbody tr:first-child .tbl-acoes' },
            { n: 3, texto: 'Organograma', contem: true },
        ],
    },
];

const CANDIDATOS = [
    'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
];
const espera = (ms) => new Promise((r) => setTimeout(r, ms));

class Cdp {
    constructor(ws) {
        this.ws = ws; this.id = 0; this.pendentes = new Map();
        ws.addEventListener('message', (ev) => {
            const msg = JSON.parse(ev.data);
            const p = this.pendentes.get(msg.id);
            if (! p) return;
            this.pendentes.delete(msg.id);
            msg.error ? p.reject(new Error(JSON.stringify(msg.error))) : p.resolve(msg.result);
        });
    }
    enviar(method, params = {}, sessionId) {
        const id = ++this.id;
        return new Promise((resolve, reject) => {
            this.pendentes.set(id, { resolve, reject });
            this.ws.send(JSON.stringify({ id, method, params, sessionId }));
        });
    }
}

async function abrirNavegador(porta, perfil) {
    const exe = CANDIDATOS.find((p) => existsSync(p));
    if (! exe) throw new Error('Nenhum Chromium encontrado.');
    const proc = spawn(exe, ['--headless=new', `--remote-debugging-port=${porta}`, `--user-data-dir=${perfil}`,
        '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--lang=pt-BR', 'about:blank'], { stdio: 'ignore' });
    for (let i = 0; i < 60; i++) {
        try {
            const { webSocketDebuggerUrl } = await (await fetch(`http://127.0.0.1:${porta}/json/version`)).json();
            if (webSocketDebuggerUrl) return { proc, url: webSocketDebuggerUrl };
        } catch { /* subindo */ }
        await espera(250);
    }
    throw new Error('Navegador não abriu a porta de depuração.');
}

async function avaliar(cdp, s, fn, ...args) {
    const { result, exceptionDetails } = await cdp.enviar('Runtime.evaluate', {
        expression: `(${fn})(...${JSON.stringify(args)})`, returnByValue: true, awaitPromise: true,
    }, s);
    if (exceptionDetails) throw new Error(exceptionDetails.exception?.description ?? exceptionDetails.text);
    return result.value;
}

async function esperarMontagem(cdp, s, seletor = 'main, form') {
    // 120 s: o primeiro acesso depois de subir o Vite transforma centenas de módulos.
    for (let i = 0; i < 600; i++) {
        const ok = await avaliar(cdp, s, (sel) => document.readyState === 'complete' && !! document.querySelector(sel), seletor);
        if (ok) { await espera(1500); return; }
        await espera(200);
    }
    const estado = await avaliar(cdp, s, () => `${location.href} | ${document.readyState} | ${document.body?.innerText.slice(0, 80)}`);
    throw new Error(`A página não montou "${seletor}". Estado: ${estado}`);
}

async function ir(cdp, s, rota) {
    await cdp.enviar('Page.navigate', { url: `${BASE}${rota}` }, s);
    await esperarMontagem(cdp, s);
}

async function entrar(cdp, s) {
    await cdp.enviar('Page.navigate', { url: `${BASE}/login` }, s);
    await esperarMontagem(cdp, s, '#email, main');
    // Sessão de uma rodada anterior ainda viva: o /login já redireciona para dentro.
    if (await avaliar(cdp, s, () => location.pathname) !== '/login') return;
    await avaliar(cdp, s, async (email, senha) => {
        const set = (sel, v) => { const el = document.querySelector(sel); el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); };
        set('#email', email); set('#password', senha);
        await new Promise((r) => setTimeout(r, 150));
        document.querySelector('form').requestSubmit();
    }, EMAIL, SENHA);
    for (let i = 0; i < 60; i++) {
        await espera(250);
        if (await avaliar(cdp, s, () => location.pathname) !== '/login') return;
    }
    throw new Error('Login recusado (senha do usuário local mudou? ver CLAUDE.md, "Usuário de teste").');
}

/** POST com o token XSRF do cookie, igual ao axios do app. */
async function postar(cdp, s, rota) {
    const status = await avaliar(cdp, s, async (url) => {
        const token = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) ?? [])[1] ?? '');
        const r = await fetch(url, { method: 'POST', headers: { 'X-XSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' }, redirect: 'manual' });
        return r.status;
    }, `${BASE}${rota}`);
    if (status >= 400) throw new Error(`POST ${rota} respondeu ${status}`);
}

/*
 * Roda DENTRO da página: troca dado de cliente por fictício e esconde o banner de
 * simulação. Determinístico (o mesmo nome real vira sempre o mesmo fictício na página).
 */
function mascarar(funcionarios) {
    const FICTICIOS = [
        'SUPERMERCADO BOA COMPRA LTDA', 'DROGARIA VIDA SAUDAVEL LTDA', 'MERCADO PRIMAVERA LTDA',
        'COMERCIAL ALVORADA EIRELI', 'ATACADO SOL NASCENTE S.A.', 'FARMACIA BEM-ESTAR LTDA',
        'PADARIA PAO DOURADO ME', 'LOJAS HORIZONTE LTDA', 'AUTO POSTO ESTRADA REAL LTDA',
        'RESTAURANTE SABOR DA TERRA ME', 'EMPORIO DO VALE LTDA', 'SUPERMERCADOS BOM PRECO LTDA',
        'DISTRIBUIDORA NOVA ERA LTDA', 'MERCADINHO SAO JORGE ME', 'HORTIFRUTI CAMPO VERDE LTDA',
        'ACOUGUE BOI DE OURO ME', 'CONVENIENCIA PONTO CERTO LTDA', 'DROGARIA POPULAR DO CENTRO LTDA',
        'MAGAZINE ESTRELA GUIA LTDA', 'COMERCIO DE ALIMENTOS SERRA AZUL LTDA', 'SUPERMERCADO FAMILIA FELIZ LTDA',
        'PAPELARIA LETRA VIVA ME', 'MERCADO CENTRAL DA VILA LTDA', 'ATACADAO DO POVO LTDA',
        'LANCHONETE BOM APETITE ME', 'FARMA SAUDE E VIDA LTDA', 'SACOLAO VERDE VIVO LTDA',
        'SUPERMERCADOS CAMINHO DO SOL LTDA', 'LOJA DE CONVENIENCIA NOITE E DIA ME', 'ARMAZEM SANTA LUZIA LTDA',
    ];
    const ehFuncionario = new Set(funcionarios.map((f) => f.toUpperCase().trim()));
    const mapa = new Map();
    let proximo = 0;
    const ficticio = (real) => {
        if (! mapa.has(real)) mapa.set(real, FICTICIOS[proximo++ % FICTICIOS.length]);
        return mapa.get(real);
    };
    const candidatos = new Set();
    const aceitar = (t) => {
        t = (t ?? '').trim();
        if (t.length < 4 || ! /[A-Za-zÀ-ú]{3}/.test(t) || /R\$/.test(t) || ehFuncionario.has(t.toUpperCase())) return;
        candidatos.add(t);
    };
    const pareceEmpresa = /^[A-ZÀ-Ú0-9&.,'\-\/ ]{4,}\b(LTDA|S\.?\s?A\.?|S\/A|EIRELI|ME|EPP|MEI|CIA)\.?$/;

    document.querySelectorAll('.tbl-main').forEach((e) => aceitar(e.textContent));
    // Coluna Cliente/Lead das tabelas: o primeiro texto da célula é o nome, qualquer que
    // seja a marcação (a linha de cliente com filiais não usa .tbl-main).
    document.querySelectorAll('table').forEach((tab) => {
        const ths = [...tab.querySelectorAll('thead th')];
        const i = ths.findIndex((th) => /^(cliente|lead|razão social|empresa)$/i.test(th.textContent.trim()));
        if (i < 0) return;
        tab.querySelectorAll('tbody > tr').forEach((tr) => {
            const td = tr.children[i];
            if (! td) return;
            const w = document.createTreeWalker(td, NodeFilter.SHOW_TEXT);
            for (let n = w.nextNode(); n; n = w.nextNode()) if (n.nodeValue.trim().length > 3) { aceitar(n.nodeValue); break; }
        });
    });
    // Título dos cards do funil de leads (pode ser nome de pessoa física, MEI).
    // Sem o filtro de tamanho de aceitar(): "K & D" também é nome de cliente.
    // Só em /leads: o KpiTile usa a mesma marcação para o rótulo do número.
    if (location.pathname === '/leads') document.querySelectorAll('p.truncate.font-medium[title]').forEach((e) => {
        const t = e.getAttribute('title').trim();
        if (t && ! ehFuncionario.has(t.toUpperCase())) candidatos.add(t);
    });
    document.querySelectorAll('[title]').forEach((e) => {
        const t = e.getAttribute('title').trim();
        if (t && e.textContent.trim() === t && pareceEmpresa.test(t.toUpperCase())) aceitar(t);
    });
    const caminhar = (cb) => {
        const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        for (let n = w.nextNode(); n; n = w.nextNode()) cb(n);
    };
    caminhar((n) => { if (pareceEmpresa.test(n.nodeValue.trim())) aceitar(n.nodeValue); });

    const nomes = [...candidatos].sort((a, b) => b.length - a.length);
    const cnpjs = new Map();
    const cnpj = (m, i) => cnpjs.get(m.replace(/\D/g, '')) ?? (cnpjs.set(m.replace(/\D/g, ''), cnpjNovo(m, cnpjs.size)), cnpjs.get(m.replace(/\D/g, '')));
    const cnpjNovo = (m, i) => { const d = String(11222333 + (m.length * 7919 + i) % 8000000).padStart(8, '0'); return `${d.slice(0, 2)}.${d.slice(2, 5)}.${d.slice(5, 8)}/0001-${String(10 + i % 89)}`; };
    let k = 0;
    const trocar = (txt) => {
        if (! txt) return txt;
        for (const real of nomes) if (txt.includes(real)) txt = txt.split(real).join(ficticio(real));
        txt = txt.replace(/\d{2}\.\d{3}\.\d{3}\/\d{4}-\d{2}/g, (m) => cnpj(m, k++));
        txt = txt.replace(/\d{3}\.\d{3}\.\d{3}-\d{2}/g, '123.456.789-09');
        // CNPJ/CPF gravado sem máscara (orçamentos, leads do site).
        txt = txt.replace(/\b\d{14}\b/g, (m) => cnpj(m, k++).replace(/\D/g, ''));
        txt = txt.replace(/\b\d{11}\b/g, '12345678909');
        txt = txt.replace(/\(?\b\d{2}\)?\s?9?\d{4}-?\d{4}\b/g, (m) => (m.includes('-') || m.includes('(') ? '(11) 98765-4321' : m));
        txt = txt.replace(/[\w.+-]+@(?!autopel)[\w-]+\.[\w.]+/gi, 'contato@cliente-exemplo.com.br');
        return txt;
    };
    caminhar((n) => { const novo = trocar(n.nodeValue); if (novo !== n.nodeValue) n.nodeValue = novo; });
    document.querySelectorAll('[title]').forEach((e) => e.setAttribute('title', trocar(e.getAttribute('title'))));
    document.querySelectorAll('input, textarea').forEach((e) => { if (e.value) e.value = trocar(e.value); });

    // Endereço e CEP da ficha do cliente (rótulo seguido do valor).
    [...document.querySelectorAll('dt, p, span, div')].forEach((el) => {
        if (el.children.length) return;
        const r = el.textContent.trim().toLowerCase();
        const valor = el.nextElementSibling;
        if (! valor) return;
        if (r === 'endereço') {
            const w = document.createTreeWalker(valor, NodeFilter.SHOW_TEXT);
            let primeiro = true;
            for (let n = w.nextNode(); n; n = w.nextNode()) {
                if (! n.nodeValue.trim()) continue;
                n.nodeValue = primeiro ? 'RUA DAS FLORES 100 — CAMPINAS/SP' : '';
                primeiro = false;
            }
        }
        if (r === 'cep') valor.textContent = '13010000';
    });

    // Coluna "Grupo": nome do grupo econômico do cliente também é dado de cliente.
    const GRUPOS = ['GRUPO HORIZONTE', 'REDE BOA COMPRA', 'GRUPO SOL NASCENTE', 'REDE VIDA', 'GRUPO SERRA AZUL'];
    document.querySelectorAll('table').forEach((tab) => {
        const ths = [...tab.querySelectorAll('thead th')];
        const i = ths.findIndex((th) => th.textContent.trim().toLowerCase() === 'grupo');
        if (i < 0) return;
        tab.querySelectorAll('tbody > tr').forEach((tr, j) => {
            const td = tr.children[i];
            if (td && td.textContent.trim() && ! /CLIENTES DIVERSOS/i.test(td.textContent)) td.textContent = GRUPOS[j % GRUPOS.length];
        });
    });

    // Pill "Dados: desatualizado" (o ambiente local tem dado velho) e botão do assistente.
    [...document.querySelectorAll('span, div')].filter((el) => /^Dados:/i.test(el.textContent.trim()) && el.textContent.length < 40)
        .forEach((el) => { el.style.display = 'none'; });
    [...document.querySelectorAll('body *')].filter((el) => {
        if (getComputedStyle(el).position !== 'fixed') return false;
        const r = el.getBoundingClientRect();
        return r.width < 90 && r.height < 90 && innerHeight - r.bottom < 200 && innerWidth - r.right < 80;
    }).forEach((el) => { el.style.display = 'none'; });

    // Funil: o banco local tem todo lead em "Novo". Espalha alguns cards pelas outras
    // colunas só para o print mostrar o quadro em uso.
    const colunas = [...document.querySelectorAll('div')].filter((d) => /^(Novo|Em contato|Orçamento|Negociação)/i.test(d.firstElementChild?.textContent.trim() ?? '') && d.querySelector('p.truncate'));
    const cards = [...document.querySelectorAll('p.truncate.font-medium[title]')].map((p) => p.closest('[class*="rounded"][class*="border"]'));
    [...document.querySelectorAll('p, div')].filter((el) => /^Nenhum lead nesta etapa\.?$/.test(el.textContent.trim())).forEach((vazio, i) => {
        const destino = vazio.parentElement;
        const mover = cards.slice(1 + i * 2, 3 + i * 2).filter(Boolean);
        if (! mover.length) return;
        vazio.remove();
        mover.forEach((c) => destino.appendChild(c));
        // Contador no cabeçalho da coluna acompanha.
        let col = destino;
        while (col && ! col.firstElementChild?.textContent.match(/\d+\s*$/)) col = col.parentElement;
        const badge = col && [...col.firstElementChild.querySelectorAll('span')].find((sp) => /^\d+$/.test(sp.textContent.trim()));
        if (badge) badge.textContent = String(mover.length);
    });

    // Faixa do webhook do site (só admin, mostra o endereço local).
    [...document.querySelectorAll('div')].filter((el) => /^\W*Webhook ligado/i.test(el.textContent.trim()) && el.textContent.length < 400)
        .slice(-1).forEach((el) => { el.style.display = 'none'; });

    // Banner âmbar da simulação: não é o que o vendedor vê.
    [...document.querySelectorAll('button')].filter((b) => /Encerrar simula/.test(b.textContent))
        .forEach((b) => {
            // Sobe só enquanto o pai for a própria faixa (texto curto); acima dela está o
            // layout inteiro, e escondê-lo deixa o print em branco.
            let el = b;
            while (el.parentElement && el.parentElement.textContent.trim().length < 300) el = el.parentElement;
            el.style.display = 'none';
        });

    return nomes.length;
}

/** Localiza cada alvo e devolve o retângulo em px CSS, já relativo ao topo da página. */
function localizar(alvos, topo = 0, altura = Infinity) {
    const visivel = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden'; };
    return alvos.map((a) => {
        let lista = [...document.querySelectorAll(a.sel ?? '*')].filter(visivel);
        if (a.texto) {
            // textContent, não innerText: o innerText devolve o texto já em MAIÚSCULAS quando
            // o CSS usa `uppercase` (cabeçalho de card e de tabela).
            const alvo = a.texto.toLocaleLowerCase('pt-BR');
            lista = lista.filter((el) => {
                const t = (el.textContent ?? '').trim().replace(/\s+/g, ' ').toLocaleLowerCase('pt-BR');
                return a.contem ? t.startsWith(alvo) : t === alvo;
            });
            lista.sort((x, y) => { const rx = x.getBoundingClientRect(), ry = y.getBoundingClientRect(); return rx.width * rx.height - ry.width * ry.height; });
        }
        // Prefere o que cai dentro do recorte do print (o mesmo texto pode se repetir
        // mais abaixo, ex.: "Venda" no card de meta e na Evolução Comercial).
        const dentro = (el) => { const y = el.getBoundingClientRect().top + scrollY; return y >= topo && y < topo + altura; };
        const el = lista.find(dentro) ?? lista[0];
        if (! el) return { n: a.n, achou: false };
        const r = el.getBoundingClientRect();
        return { n: a.n, achou: true, x: Math.round(r.left + scrollX), y: Math.round(r.top + scrollY), w: Math.round(r.width), h: Math.round(r.height) };
    });
}

async function main() {
    mkdirSync(PASTA, { recursive: true });
    const perfil = mkdtempSync(join(tmpdir(), 'crm-manual-'));
    const { proc, url } = await abrirNavegador(9400 + Math.floor(Math.random() * 500), perfil);
    const ws = new WebSocket(url);
    await new Promise((r) => ws.addEventListener('open', r));
    const cdp = new Cdp(ws);
    const { targetId } = await cdp.enviar('Target.createTarget', { url: 'about:blank' });
    const { sessionId: s } = await cdp.enviar('Target.attachToTarget', { targetId, flatten: true });
    await cdp.enviar('Page.enable', {}, s);

    const saida = existsSync(join(PASTA, 'marcadores.json')) ? JSON.parse(readFileSync(join(PASTA, 'marcadores.json'), 'utf8')) : {};
    let papel = null;

    try {
        await cdp.enviar('Emulation.setDeviceMetricsOverride', { width: 1440, height: 1000, deviceScaleFactor: ESCALA, mobile: false }, s);
        await entrar(cdp, s);

        for (const tela of TELAS) {
            if (SO && ! SO.includes(tela.nome)) continue;

            if (tela.como !== papel) {
                await ir(cdp, s, '/dashboard');
                if (tela.como === 'vendedora') await postar(cdp, s, `/simulacao/${VENDEDORA_ID}`);
                else if (papel === 'vendedora') await postar(cdp, s, '/simulacao/encerrar');
                papel = tela.como;
            }

            await cdp.enviar('Emulation.setDeviceMetricsOverride', {
                width: tela.largura, height: tela.altura, deviceScaleFactor: ESCALA, mobile: !! tela.celular,
            }, s);
            await ir(cdp, s, tela.rota);
            if (tela.clicar) {
                await avaliar(cdp, s, (txt) => [...document.querySelectorAll('button, a')]
                    .find((b) => b.textContent.trim().toLowerCase() === txt.toLowerCase())?.click(), tela.clicar);
                await espera(2500);
            }
            await avaliar(cdp, s, () => window.scrollTo(0, 0));
            const trocados = await avaliar(cdp, s, mascarar, FUNCIONARIOS);
            await espera(300);
            // `rolarAte`: o print começa um pouco acima desse texto, em vez do topo da página.
            let topo = 0;
            if (tela.rolarAte) {
                const [m] = await avaliar(cdp, s, localizar, [{ n: 0, texto: tela.rolarAte }]);
                if (m.achou) topo = Math.max(0, m.y - 40);
            }
            const marcadores = (await avaliar(cdp, s, localizar, tela.alvos, topo, tela.altura))
                .map((m) => (m.achou ? { ...m, y: m.y - topo } : m));

            const { data } = await cdp.enviar('Page.captureScreenshot', {
                format: 'png', captureBeyondViewport: topo > 0,
                clip: { x: 0, y: topo, width: tela.largura, height: tela.altura, scale: 1 },
            }, s);
            writeFileSync(join(PASTA, `${tela.nome}.png`), Buffer.from(data, 'base64'));
            saida[tela.nome] = { largura: tela.largura, altura: tela.altura, marcadores };

            const faltou = marcadores.filter((m) => ! m.achou).map((m) => m.n);
            console.log(`${tela.nome}: ${trocados} nomes trocados${faltou.length ? `, NÃO ACHOU alvo(s) ${faltou.join(',')}` : ''}`);
        }
    } finally {
        if (papel === 'vendedora') await postar(cdp, s, '/simulacao/encerrar').catch(() => {});
        writeFileSync(join(PASTA, 'marcadores.json'), JSON.stringify(saida, null, 1));
        ws.close();
        proc.kill();
        await espera(1500);
        try { rmSync(perfil, { recursive: true, force: true }); } catch { /* Edge ainda segurando o perfil */ }
    }
}

main().catch((e) => { console.error(e.message); process.exit(1); });
