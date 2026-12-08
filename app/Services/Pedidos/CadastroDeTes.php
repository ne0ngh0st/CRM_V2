<?php

namespace App\Services\Pedidos;

use Illuminate\Support\Facades\DB;

/**
 * Cadastro de TES de saída do TOTVS, espelhado na tabela `tes`.
 *
 * A lista versionada (`database/data/tes.json`, 169 TES de saída) veio do "Relatório de
 * TES" do Protheus em 2026-12-07. Só o código, o CFOP, o texto padrão (que é o
 * `DESC_TES` do relatório 232) e a finalidade. A CATEGORIA não é gravada no JSON: sai de
 * {@see TipoOperacao::deduzir()} a cada carga, para a regra morar num lugar só.
 *
 * ⚠️ O relatório de TES NÃO traz a coluna "Gera Duplicata" (F4_DUPLIC). Quem diz se um
 * item gera financeiro continua sendo o `GERAFINANCEIRO` de cada linha do 232.
 */
class CadastroDeTes
{
    public const ARQUIVO = 'database/data/tes.json';

    /** @return list<array{codigo: string, cfop: string, texto_padrao: string, finalidade: string}> */
    public static function doArquivo(): array
    {
        return json_decode((string) file_get_contents(base_path(self::ARQUIVO)), true);
    }

    /**
     * Grava (ou atualiza) as TES e recalcula a categoria de cada uma.
     *
     * @param  iterable<array{codigo: string, cfop?: ?string, texto_padrao?: ?string, finalidade?: ?string}>  $lista
     * @return int quantas TES foram gravadas
     */
    public static function sincronizar(iterable $lista): int
    {
        $agora = now();
        $linhas = [];

        foreach ($lista as $tes) {
            $codigo = trim((string) $tes['codigo']);
            if ($codigo === '') {
                continue;
            }

            $linhas[$codigo] = [
                'codigo' => $codigo,
                'cfop' => self::ouNull($tes['cfop'] ?? null),
                'texto_padrao' => self::ouNull($tes['texto_padrao'] ?? null),
                'finalidade' => self::ouNull($tes['finalidade'] ?? null),
                'categoria' => TipoOperacao::deduzir($tes['cfop'] ?? null, $tes['finalidade'] ?? null),
                'created_at' => $agora,
                'updated_at' => $agora,
            ];
        }

        foreach (array_chunk(array_values($linhas), 500) as $lote) {
            DB::table('tes')->upsert($lote, ['codigo'], ['cfop', 'texto_padrao', 'finalidade', 'categoria', 'updated_at']);
        }

        return count($linhas);
    }

    /**
     * TES que apareceu num relatório e não está no cadastro: entra SEM categoria, com a
     * descrição do relatório. Não descartar (decisão do Tony, caso da 989): o item fica
     * visível, cai na regra do GERAFINANCEIRO, e o import avisa.
     *
     * @param  array<string, string>  $descricaoPorCodigo
     * @return list<string> os códigos que eram novos
     */
    public static function registrarDesconhecidas(array $descricaoPorCodigo): array
    {
        if ($descricaoPorCodigo === []) {
            return [];
        }

        $existentes = DB::table('tes')->whereIn('codigo', array_map('strval', array_keys($descricaoPorCodigo)))->pluck('codigo')->all();
        $novas = array_diff(array_map('strval', array_keys($descricaoPorCodigo)), $existentes);

        $agora = now();
        foreach ($novas as $codigo) {
            DB::table('tes')->insertOrIgnore([
                'codigo' => $codigo,
                'texto_padrao' => self::ouNull($descricaoPorCodigo[$codigo] ?? null),
                'categoria' => null,
                'created_at' => $agora,
                'updated_at' => $agora,
            ]);
        }

        return array_values($novas);
    }

    /** @return list<array{codigo: string, texto: ?string}> TES do cadastro ainda sem categoria */
    public static function naoClassificadas(): array
    {
        return DB::table('tes')->whereNull('categoria')->orderBy('codigo')
            ->get(['codigo', 'texto_padrao'])
            ->map(fn ($t) => ['codigo' => $t->codigo, 'texto' => $t->texto_padrao])
            ->all();
    }

    private static function ouNull(mixed $valor): ?string
    {
        $valor = trim((string) $valor);

        return $valor === '' ? null : $valor;
    }
}
