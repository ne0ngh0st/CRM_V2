<?php

namespace App\Services\Cache;

use Illuminate\Support\Carbon;

/**
 * Monta a chave de cache de uma agregação escopada.
 *
 * ⚠️ POR QUE ISTO EXISTE (Regra de ouro nº 8):
 * até 2026-08-27 cada bloco do Dashboard montava a própria chave com
 * `implode(',', $codVendedores)`, **sem ordenar** — e um deles (orcamentosStats) fazia
 * `sort()+md5()` por conta própria. Enquanto só o controller lia e escrevia, ninguém
 * notava. Com o job de cache warming (Fase 3) escrevendo as mesmas chaves, essa
 * divergência vira um bug mudo: o job grava `a,b`, o controller lê `b,a`, o cache nunca
 * acerta e o aquecimento simplesmente não faz nada — sem erro, sem log, sem sintoma
 * além de "continua lento".
 *
 * Com a montagem num lugar só, isso deixa de ser possível por construção.
 */
final readonly class ChaveEscopo
{
    /**
     * Muda quando o FORMATO dos dados cacheados muda de forma incompatível.
     *
     * Bumpar aqui invalida tudo de uma vez, sem precisar de flush: as chaves novas
     * simplesmente não colidem com as antigas, e as velhas expiram sozinhas pelo TTL.
     *
     * Histórico:
     *   v1 → v2 (2026-09-04) — `meta-gauge` passou a devolver `{venda, faturamento}` no
     *   lugar de `{mes, ano}`. Sem o bump, um payload v1 ainda quente seria entregue ao
     *   front novo, que leria `metaGauge.venda` como `undefined` e quebraria o card no
     *   navegador — durante os 30 minutos de TTL logo após o deploy, exatamente quando
     *   ninguém está olhando para o console de quem já estava logado.
     *
     *   v2 → v3 (2026-09-05) — `potencial-carteira` passou a devolver `inativos` e, por
     *   família, `potencialAtivos`/`potencialInativos`, quando o card deixou de medir só a
     *   carteira ativa. Reproduzido em dev ANTES do deploy, e o sintoma é o mesmo de v1:
     *   o card renderizou o subtítulo com o total antigo e a linha "ativos · inativos"
     *   SEM OS NÚMEROS, porque os campos novos vinham `undefined` do payload quente. Não
     *   quebra nada em vermelho — só mostra um card mutilado para quem já estava logado.
     *
     *   ⚠️ Aconteceu DUAS vezes no mesmo dia: a segunda ao renomear `parados` para
     *   `inativos`, já dentro do v3. Renomear campo de payload cacheado é mudança de
     *   formato como qualquer outra. Como o v3 ainda não tinha ido a produção, bastou
     *   limpar o cache de dev — se já tivesse ido, teria exigido v4.
     *
     *   v3 → v4 (2026-09-06) — `venda-comparacao` e `faturamento-comparacao` passaram a
     *   carregar `dias` e `mesCorrente` para a aba de retrato diário. Mudança de formato
     *   de bloco JÁ EM PRODUÇÃO (o v3 subiu no dia anterior), então aqui o bump é
     *   obrigatório: sem ele a aba Dia abriria vazia por 30 min após o deploy, para quem
     *   já estava logado.
     *
     *   v4 → v5 (2026-09-08) — `segmentos-inativos` passou a carregar `peso`, `potencial`,
     *   `totalPotencial` e `totalCarteira` quando a diretoria entregou a matriz de pesos. Bloco JÁ EM
     *   PRODUÇÃO (subiu no dia anterior): sem o bump, a coluna Potencial e o total do
     *   rodapé sairiam vazios por 30 min após o deploy, para quem já estava logado.
     *
     *   v5 → v6 (2026-09-08, horas depois) — o mesmo bloco voltou a listar TODOS os
     *   segmentos, porque o total tem que bater com o card ao lado: `totalCarteira` saiu
     *   (virou igual a `total`) e entraram `atendido` por linha e `atendidos` no topo.
     *   Dois bumps no mesmo dia é o custo de mudar de ideia sobre o formato com o bloco já
     *   no ar — e é mais barato que o card mutilado.
     *
     *   v6 → v7 (2026-09-11) — `carteira-segmento` (e o `carteira-kpis` da própria
     *   Carteira, que compartilha o resolver) passou a contar CLIENTES em vez de FILIAIS:
     *   92.209 viram 39.692 no escopo empresa. Aqui o payload não mudou de FORMA, mudou
     *   de VALOR — e é por isso que o bump importa ainda mais: sem ele o card seguiria
     *   mostrando a contagem velha por até 30 min, ao lado de uma tabela já agrupada, e
     *   ninguém suspeitaria de cache. Não haveria nada quebrado para acusar.
     *
     *   v7 → v8 (2026-09-14) — `pedidos-atencao` passou a carregar `totalAberto` e
     *   `valorEmAberto` (o total da carteira de pedidos, ao lado do que está em risco).
     *   Bloco JÁ EM PRODUÇÃO: sem o bump, o tile novo apareceria vazio — `R$ NaN`, que é
     *   o que `Intl.NumberFormat` faz com `undefined` — por até 30 min depois do deploy,
     *   só para quem já estava logado.
     *
     *   v8 → v9 (2026-09-15) — os filtros de status e de aderência da Carteira passaram a
     *   consolidar por cliente (antes comparavam filial por filial), e o card deixou de
     *   aplicar a si as duas facetas que desenha. `carteira-kpis` e
     *   `carteira-total-agrupado` mudam de VALOR com os mesmos filtros: 1.009 viraram 955
     *   no caso que motivou o conserto, e 420 viraram 408 em `aderencia=fora`. Mesmo caso
     *   do v6 → v7 — a forma não muda, e é justamente por isso que o bump importa: sem
     *   ele a tela seguiria mostrando o número errado por até 10 min depois do deploy, com
     *   o código novo no ar e nada quebrado para acusar. Quem for conferir o conserto na
     *   hora veria o bug.
     *
     *   v9 → v10 (2026-09-29) — `pedidos-atencao` passou a contar só pedido em aberto que
     *   está no último relatório 200 (`Pedido::naCarteiraAberta()`). Pedido de mês
     *   anterior que já faturou deixava de sair da carteira. Muda de VALOR, não de forma.
     *
     *   v10 → v11 (2026-12-08) — `pedidos.valor_total` passou a ser só a VENDA (TES de
     *   venda/serviço/entrega futura com financeiro) e as contagens ganharam `deVenda()`.
     *   O 232 de dezembro já tinha entrado com remessa e transferência somadas: sem o bump,
     *   o Painel seguiria com a venda dobrada por até 30 min depois do deploy.
     */
    public const VERSAO = 'v11';

    private const PREFIXO = 'agg';

    /** Acima disso a assinatura vira hash — chave gigante é ruim de ler e de armazenar. */
    private const LIMITE_LEGIVEL = 80;

    private function __construct(private string $assinatura) {}

    /**
     * Escopo por código de vendedor. `null` = empresa inteira (admin/diretor sem filtro).
     *
     * @param  array<string>|null  $codVendedores
     */
    public static function deCodVendedores(?array $codVendedores): self
    {
        return new self(self::normalizar($codVendedores, 'cv'));
    }

    /**
     * Escopo por id de usuário — usado pelos blocos que agregam por `user_id`
     * (ligações, observações, orçamentos), já que cod_vendedor pode ser compartilhado.
     *
     * @param  array<int>|null  $usuarioIds
     */
    public static function deUsuarioIds(?array $usuarioIds): self
    {
        return new self(self::normalizar($usuarioIds, 'uid'));
    }

    /**
     * Chave estável para um bloco.
     *
     * @param  array<string, scalar>  $extras  discriminadores adicionais (ex.: ['ano' => 2026])
     */
    public function para(string $bloco, array $extras = []): string
    {
        $partes = [self::PREFIXO, self::VERSAO, $bloco];

        ksort($extras);
        foreach ($extras as $nome => $valor) {
            $partes[] = "{$nome}={$valor}";
        }

        $partes[] = $this->assinatura;

        return implode(':', $partes);
    }

    /**
     * Igual a `para()`, mas com a data de hoje embutida.
     *
     * ⚠️ Obrigatório para qualquer agregação que dependa de `now()` por dentro — como
     * `carteiraSegmento` (limiares de 290/365 dias desde a última compra) e
     * `pedidosAtencao` (atrasado/vencendo em 7 dias). Sem a data na chave, um valor
     * calculado hoje continuaria válido amanhã com os limiares errados. Com TTL de 15
     * minutos isso era invisível; com o TTL de 30 minutos da Fase 3, não seria.
     *
     * @param  array<string, scalar>  $extras
     */
    public function paraDoDia(string $bloco, array $extras = []): string
    {
        return $this->para($bloco, $extras + ['d' => Carbon::now()->toDateString()]);
    }

    /**
     * Ordem, duplicata e tipo não podem mudar a chave: `['b','a']`, `['a','b']` e
     * `['a','b','a']` descrevem o mesmo escopo e precisam gerar a mesma string.
     *
     * @param  array<int|string>|null  $valores
     */
    private static function normalizar(?array $valores, string $tipo): string
    {
        if ($valores === null) {
            return "{$tipo}:todos";
        }

        if ($valores === []) {
            return "{$tipo}:nenhum";
        }

        $normalizados = array_map('strval', $valores);
        $normalizados = array_values(array_unique($normalizados));
        sort($normalizados);

        $lista = implode(',', $normalizados);

        return strlen($lista) > self::LIMITE_LEGIVEL
            ? "{$tipo}:h:".md5($lista)
            : "{$tipo}:{$lista}";
    }
}
