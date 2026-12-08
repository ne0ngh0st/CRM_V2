<?php

namespace App\Console\Commands;

use App\Services\Pedidos\CadastroDeTes;
use App\Services\Pedidos\TipoOperacao;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Recarrega o cadastro de TES e recalcula o que conta como venda em TODOS os pedidos.
 *
 *   php artisan tes:importar                        # relê database/data/tes.json
 *   php artisan tes:importar "Relatório de TES.xls" # lê o relatório do Protheus e
 *                                                   # regrava o JSON versionado
 *
 * Rodar quando o fiscal criar TES nova, ou quando a regra de categoria mudar em
 * TipoOperacao::deduzir(). O recálculo é o mesmo SQL que o import do 232 usa.
 */
class ImportarTes extends Command
{
    protected $signature = 'tes:importar {arquivo? : "Relatório de TES" exportado do Protheus (.xls/.xlsx)}
        {--sem-recalculo : só grava o cadastro, sem recalcular os pedidos}';

    protected $description = 'Carrega o cadastro de TES de saída e recalcula a venda dos pedidos';

    public function handle(): int
    {
        $arquivo = $this->argument('arquivo');

        if ($arquivo !== null) {
            if (! is_file($arquivo)) {
                $this->error("Arquivo não encontrado: {$arquivo}");

                return self::FAILURE;
            }

            $lista = $this->lerRelatorio($arquivo);
            file_put_contents(
                base_path(CadastroDeTes::ARQUIVO),
                json_encode($lista, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n"
            );
            $this->line('JSON versionado regravado: '.CadastroDeTes::ARQUIVO.' (commitar).');
        } else {
            $lista = CadastroDeTes::doArquivo();
        }

        $gravadas = CadastroDeTes::sincronizar($lista);
        $this->info("TES de saída gravadas: {$gravadas}");

        foreach (DB::table('tes')->selectRaw('categoria, COUNT(*) n')->groupBy('categoria')->orderBy('categoria')->get() as $g) {
            $this->line(sprintf('  %-28s %d', TipoOperacao::rotulo($g->categoria), $g->n));
        }

        $semCategoria = CadastroDeTes::naoClassificadas();
        if ($semCategoria !== []) {
            $this->warn('TES sem categoria (contam pela regra do GERAFINANCEIRO): '
                .implode(', ', array_map(fn ($t) => $t['codigo'].' '.$t['texto'], $semCategoria)));
        }

        if (! $this->option('sem-recalculo')) {
            $inicio = microtime(true);
            TipoOperacao::recalcular();
            $this->info(sprintf('Pedidos recalculados em %.1f s.', microtime(true) - $inicio));
        }

        return self::SUCCESS;
    }

    /** @return list<array{codigo: string, cfop: string, texto_padrao: string, finalidade: string}> */
    private function lerRelatorio(string $arquivo): array
    {
        $linhas = IOFactory::load($arquivo)->getActiveSheet()->toArray(null, false, false, false);
        $cabecalho = array_map(fn ($c) => trim((string) $c), array_shift($linhas));
        $col = array_flip($cabecalho);

        foreach (['Cod. do Tipo', 'Tipo do TES', 'Cod. Fiscal', 'Txt Padrao', 'Finalidade'] as $obrigatoria) {
            if (! isset($col[$obrigatoria])) {
                throw new \RuntimeException("Coluna \"{$obrigatoria}\" não encontrada no relatório de TES.");
            }
        }

        $lista = [];
        foreach ($linhas as $l) {
            if (trim((string) $l[$col['Tipo do TES']]) === 'Entrada') {
                continue;
            }
            $lista[] = [
                'codigo' => trim((string) $l[$col['Cod. do Tipo']]),
                'cfop' => trim((string) $l[$col['Cod. Fiscal']]),
                'texto_padrao' => trim((string) $l[$col['Txt Padrao']]),
                'finalidade' => trim((string) $l[$col['Finalidade']]),
            ];
        }

        return array_values(array_filter($lista, fn ($t) => $t['codigo'] !== ''));
    }
}
