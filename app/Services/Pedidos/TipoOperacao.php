<?php

namespace App\Services\Pedidos;

use Illuminate\Support\Facades\DB;

/**
 * Tipo de operação de um item de pedido: o que a TES do TOTVS diz que ele é.
 *
 * 🥇 Desde 2026-12-07 o relatório 232 traz TODAS as saídas, e não só as que geram
 * financeiro: transferência entre filiais, remessa, bonificação, troca, entrega futura.
 * Em dezembro/2026 isso era R$ 16,7 mi de linhas não-venda contra R$ 13,9 mi de venda —
 * somar tudo dobrava a venda do Painel, do /metas, do resumo diário e do BI.
 *
 * DECISÃO DO TONY (2026-12-08): conta para a venda (e para a meta) só item cuja TES é de
 * VENDA, SERVIÇO ou FATURAMENTO DE ENTREGA FUTURA, **e** que gera financeiro. Bonificação,
 * aparas e complementos de imposto NÃO contam, mesmo quando geram financeiro (aparas gera).
 *
 * Esta classe é o único lugar que responde a três perguntas (Regra de ouro nº 8):
 *   - qual a categoria de uma TES (deduzida do CFOP na carga da tabela `tes`);
 *   - quais categorias contam como venda;
 *   - como `pedido_itens.conta_venda` e os totais de `pedidos` são calculados.
 *
 * ⚠️ O cálculo é SQL e mora em {@see recalcular()} — o import do 232 e o comando
 * `tes:importar` chamam o MESMO método. Com a regra também escrita em PHP no import,
 * reclassificar uma TES daria um resultado diferente de reimportar o arquivo.
 */
class TipoOperacao
{
    /** Filtro padrão das telas de pedidos: só o que conta como venda. */
    public const PADRAO = 'venda';

    /** Opção de filtro que não recorta nada. */
    public const TODAS = 'todas';

    /** TES sem categoria (nova no TOTVS, ainda não carregada com CFOP). */
    public const NAO_CLASSIFICADA = 'nao_classificada';

    /**
     * Categoria => [rótulo, conta como venda?]. A ORDEM é a das opções do filtro.
     *
     * @var array<string, array{0: string, 1: bool}>
     */
    public const CATEGORIAS = [
        'venda' => ['Venda', true],
        'servico' => ['Serviço', true],
        'entrega_futura' => ['Venda p/ entrega futura', true],
        'bonificacao' => ['Bonificação / amostra', false],
        'transferencia' => ['Transferência entre filiais', false],
        'remessa' => ['Remessa', false],
        'devolucao' => ['Devolução / retorno', false],
        'complemento' => ['Complemento de imposto', false],
        'outras' => ['Outras saídas', false],
    ];

    /** @return list<string> */
    public static function categoriasDeVenda(): array
    {
        return array_keys(array_filter(self::CATEGORIAS, fn (array $c) => $c[1]));
    }

    public static function rotulo(?string $categoria): string
    {
        return self::CATEGORIAS[$categoria][0] ?? 'TES não classificada';
    }

    /**
     * Categoria de uma TES de SAÍDA a partir do CFOP (os 3 últimos dígitos) e da
     * finalidade do cadastro. Roda na carga da tabela `tes`, nunca por linha de pedido.
     *
     * ⚠️ A finalidade vem ANTES do CFOP só para dois casos que o CFOP classifica errado,
     * conferidos no relatório de TES de 2026-12-07: complemento de imposto (547, 539, 743
     * têm CFOP de venda) e aparas (607 e 572 têm CFOP 5949 de "outras").
     */
    public static function deduzir(?string $cfop, ?string $finalidade): ?string
    {
        $finalidade = strtoupper((string) $finalidade);
        $sufixo = substr(preg_replace('/\D/', '', (string) $cfop), 1);

        if ($sufixo === '' || $sufixo === false) {
            return null;
        }

        if (str_contains($finalidade, 'COMPLEMENTO')) {
            return 'complemento';
        }

        if (str_contains($finalidade, 'APARAS')) {
            return 'outras';
        }

        return match (true) {
            $sufixo === '933' => 'servico',
            in_array($sufixo, ['910', '911'], true) => 'bonificacao',
            in_array($sufixo, ['151', '152', '552', '557'], true) => 'transferencia',
            in_array($sufixo, ['101', '102', '109', '118', '119', '120', '401', '403', '405'], true) => 'venda',
            $sufixo === '922' => 'entrega_futura',
            // 5116/5117 é a REMESSA da venda para entrega futura: a venda já entrou pelo 5922.
            in_array($sufixo, ['116', '117'], true) => 'remessa',
            $sufixo[0] === '2', in_array($sufixo, ['411', '413', '553', '556'], true),
            str_contains($finalidade, 'DEVOLU'), str_contains($finalidade, 'RETORNO') => 'devolucao',
            // Venda de imobilizado e baixa/descarte para consumo: saída, mas não é venda comercial.
            $sufixo === '551', str_contains($finalidade, 'BAIXA DE'), str_contains($finalidade, 'DESCARTE') => 'outras',
            default => 'remessa',
        };
    }

    /**
     * Recalcula `pedido_itens.conta_venda` e os totais de `pedidos` (valor_total = venda,
     * valor_outros = o resto, conta_venda = algum item conta).
     *
     * Item conta quando gera financeiro E (a TES é de categoria de venda OU a TES não tem
     * categoria). TES sem categoria cai no `GERAFINANCEIRO` sozinho, que era a regra antes
     * desta mudança: TES nova não some da venda em silêncio — o import avisa que ela existe.
     * Item sem TES (arquivo de 32 colunas, legado) também cai aí, e lá tudo era financeiro.
     *
     * @param  list<int>|null  $pedidoIds  null = a tabela inteira (depois de reclassificar TES)
     */
    public static function recalcular(?array $pedidoIds = null): void
    {
        if ($pedidoIds === []) {
            return;
        }

        $lotes = $pedidoIds === null
            ? [null]
            : array_chunk(array_values(array_unique($pedidoIds)), 1000);

        $categorias = self::categoriasDeVenda();
        $marcadores = implode(',', array_fill(0, count($categorias), '?'));

        foreach ($lotes as $ids) {
            $filtroItem = $ids === null ? '' : ' WHERE i.pedido_id IN ('.implode(',', array_map('intval', $ids)).')';
            $filtroPedido = $ids === null ? '' : ' WHERE pedido_id IN ('.implode(',', array_map('intval', $ids)).')';

            DB::statement(
                "UPDATE pedido_itens i
                 LEFT JOIN tes t ON t.codigo = i.tes
                 SET i.conta_venda = (i.gera_financeiro = 1 AND (t.categoria IS NULL OR t.categoria IN ({$marcadores})))".$filtroItem,
                $categorias
            );

            DB::statement(
                'UPDATE pedidos p
                 JOIN (
                    SELECT pedido_id,
                           SUM(CASE WHEN conta_venda = 1 THEN valor_total ELSE 0 END) AS venda,
                           SUM(CASE WHEN conta_venda = 1 THEN 0 ELSE valor_total END) AS outros,
                           MAX(conta_venda) AS conta
                    FROM pedido_itens'.$filtroPedido.'
                    GROUP BY pedido_id
                 ) x ON x.pedido_id = p.id
                 SET p.valor_total = x.venda, p.valor_outros = x.outros, p.conta_venda = x.conta'
            );
        }
    }

    /**
     * Opções do filtro "Operação" das telas, com o rótulo já resolvido.
     *
     * @return list<array{valor: string, rotulo: string}>
     */
    public static function opcoesDoFiltro(): array
    {
        $opcoes = [['valor' => self::PADRAO, 'rotulo' => 'Vendas (contam para a meta)']];

        foreach (self::CATEGORIAS as $chave => [$rotulo, $contaVenda]) {
            if (! $contaVenda) {
                $opcoes[] = ['valor' => $chave, 'rotulo' => $rotulo];
            }
        }

        $opcoes[] = ['valor' => self::NAO_CLASSIFICADA, 'rotulo' => 'TES não classificada'];
        $opcoes[] = ['valor' => self::TODAS, 'rotulo' => 'Todas as operações'];

        return $opcoes;
    }

    /** @var array<string, object>|null cadastro de TES, carregado uma vez por processo */
    private static ?array $mapa = null;

    /** @return array<string, object{codigo: string, categoria: ?string, texto_padrao: ?string, finalidade: ?string}> */
    public static function mapa(): array
    {
        return self::$mapa ??= DB::table('tes')
            ->get(['codigo', 'categoria', 'texto_padrao', 'finalidade'])
            ->keyBy('codigo')
            ->all();
    }

    /** Para teste e para depois de recarregar o cadastro no mesmo processo. */
    public static function esquecerMapa(): void
    {
        self::$mapa = null;
    }

    /** Categoria do item: a da TES; item sem TES (arquivo antigo, legado) é venda. */
    public static function categoriaDaTes(?string $tes): ?string
    {
        if ($tes === null) {
            return self::PADRAO;
        }

        return self::mapa()[$tes]->categoria ?? null;
    }

    /**
     * Rótulo do item. TES de venda em item que NÃO conta só acontece quando a linha veio
     * sem financeiro (`GERAFINANCEIRO` = N): dizer "Venda" ali faria o vendedor procurar
     * esse valor na meta e não achar.
     */
    public static function rotuloDoItem(?string $tes, bool $contaVenda): string
    {
        $categoria = self::categoriaDaTes($tes);

        if (! $contaVenda && in_array($categoria, self::categoriasDeVenda(), true)) {
            return 'Venda sem financeiro';
        }

        return self::rotulo($categoria);
    }

    /**
     * Campos de operação de um ITEM para tela e Excel.
     *
     * @return array{tes: ?string, operacao: string, operacaoDescricao: ?string, contaVenda: bool}
     */
    public static function doItem(object $item): array
    {
        $tes = $item->tes ?? null;
        $cadastro = $tes !== null ? (self::mapa()[$tes] ?? null) : null;

        return [
            'tes' => $tes,
            'operacao' => self::rotuloDoItem($tes, (bool) ($item->conta_venda ?? true)),
            // Finalidade é o texto útil ("VENDA DE APARAS"); o DESC_TES do 232 é o genérico.
            'operacaoDescricao' => $cadastro ? ($cadastro->finalidade ?? $cadastro->texto_padrao) : null,
            'contaVenda' => (bool) ($item->conta_venda ?? true),
        ];
    }

    /**
     * Campos de operação de um PEDIDO (com `itens` carregados) para tela e Excel.
     *
     * `operacoes` lista as categorias que NÃO são venda presentes no pedido — é o que vira
     * pill na linha ("Bonificação", "Remessa"). Pedido de venda puro devolve lista vazia.
     *
     * @return array{contaVenda: bool, valorVenda: float, valorOutros: float, operacoes: list<string>}
     */
    public static function doPedido(\App\Models\Pedido $pedido): array
    {
        $operacoes = [];
        foreach ($pedido->itens as $item) {
            if (! ($item->conta_venda ?? true)) {
                $operacoes[self::rotuloDoItem($item->tes, false)] = true;
            }
        }

        return [
            'contaVenda' => (bool) $pedido->conta_venda,
            'valorVenda' => (float) $pedido->valor_total,
            'valorOutros' => (float) $pedido->valor_outros,
            'operacoes' => array_keys($operacoes),
        ];
    }

    /** Valor recebido da query string, com whitelist: desconhecido vira o padrão. */
    public static function doFiltro(?string $valor): string
    {
        $validos = array_column(self::opcoesDoFiltro(), 'valor');

        return in_array($valor, $validos, true) ? $valor : self::PADRAO;
    }
}
