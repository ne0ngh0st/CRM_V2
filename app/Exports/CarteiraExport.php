<?php

namespace App\Exports;

use App\Models\Cliente;
use App\Models\GrupoCliente;
use App\Models\Segmento;
use App\Models\SegmentoVendedor;
use App\Services\Carteira\ClienteStatusResolver;
use App\Services\Receita\PorteEmpresa;
use App\Services\Vendedores\NomeVendedorResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class CarteiraExport implements FromQuery, WithHeadings, WithMapping, WithChunkReading
{
    private Collection $nomesPorCodVendedor;

    private Collection $segmentosPorVendedor;

    private Collection $nomePorCodigo;

    private Collection $nomePorGrupo;

    public function __construct(
        private readonly Builder $query,
        private readonly ClienteStatusResolver $statusResolver,
    ) {
        // Inclui quem NAO tem conta no CRM (ex-funcionario, licitacao/SAC, e os baldes
        // do proprio TOTVS): sem isso a coluna Vendedor sai com o codigo cru para 27%
        // da base. O `?? $codigo` do `map()` e o ultimo degrau - ver o resolver.
        $this->nomesPorCodVendedor = (new NomeVendedorResolver)->todos();

        $this->segmentosPorVendedor = SegmentoVendedor::query()
            ->with('segmento')
            ->get()
            ->groupBy('cod_vendedor')
            ->map(fn ($grupo) => $grupo->pluck('segmento.codigo')->all());

        $this->nomePorCodigo = Segmento::pluck('nome', 'codigo');

        // 2.4k grupos; aqui vale carregar tudo de uma vez porque o export percorre
        // a carteira inteira em chunks e não dá pra saber quais aparecem de antemão.
        $this->nomePorGrupo = GrupoCliente::pluck('nome', 'codigo');
    }

    public function query(): Builder
    {
        /*
         * Situação na Receita de cada filial, pelo join (1:1, indexado por
         * `clientes.cnpj_digitos`) e não uma consulta por linha. Alias próprio porque o
         * filtro `?receita=` da tela pode já ter juntado `cnpj_situacoes as rf`.
         */
        return (clone $this->query)
            ->leftJoin('cnpj_situacoes as rf_export', 'rf_export.cnpj', '=', 'clientes.cnpj_digitos')
            ->addSelect('rf_export.situacao as situacao_receita', 'rf_export.capital_social as capital_receita', 'rf_export.porte as porte_receita');
    }

    public function headings(): array
    {
        return ['Cliente', 'CNPJ', 'Telefone', 'E-mail', 'Grupo', 'Vendedor', 'Estado', 'Segmento', 'Status', 'Aderência', 'Última Compra', 'Situação Receita', 'Capital social', 'Porte'];
    }

    /** @param  Cliente  $cliente */
    public function map($cliente): array
    {
        $segmentosVendedor = $this->segmentosPorVendedor[$cliente->cod_vendedor] ?? [];
        $aderencia = match (true) {
            empty($segmentosVendedor) => 'Sem segmento definido',
            $cliente->cod_segmento && in_array($cliente->cod_segmento, $segmentosVendedor, true) => 'No segmento',
            default => 'Fora do segmento',
        };
        $status = $this->statusResolver->statusPara($cliente->data_ultima_compra, now());

        return [
            $cliente->razao_social,
            $cliente->cnpj,
            \App\Support\Telefone::formatar($cliente->telefone),
            $cliente->email,
            $cliente->cod_grupo ? ($this->nomePorGrupo[$cliente->cod_grupo] ?? $cliente->cod_grupo) : null,
            $this->nomesPorCodVendedor[$cliente->cod_vendedor] ?? $cliente->cod_vendedor,
            $cliente->estado,
            $cliente->cod_segmento ? ($this->nomePorCodigo[$cliente->cod_segmento] ?? $cliente->cod_segmento) : null,
            match ($status) {
                'ativo' => 'Ativo',
                // Mesmos rótulos de `ROTULOS_STATUS_CARTEIRA` (constants/carteira.js) — só o
                // nome mudou em 2026-09-18; a chave do status continua `inativando`/`inativo`.
                'inativando' => 'Perdendo',
                default => 'A trabalhar',
            },
            $aderencia,
            optional($cliente->data_ultima_compra)->format('d/m/Y'),
            // Vazio = CNPJ nunca verificado (ou CPF). Mesmos nomes da Receita.
            $cliente->situacao_receita,
            // Número, não texto formatado: quem abre no Excel quer somar e ordenar.
            $cliente->capital_receita !== null ? (float) $cliente->capital_receita : null,
            PorteEmpresa::rotulo($cliente->porte_receita),
        ];
    }

    public function chunkSize(): int
    {
        return 1000;
    }
}
