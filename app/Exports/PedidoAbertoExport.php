<?php

namespace App\Exports;

use App\Models\Pedido;
use App\Services\Pedidos\TipoOperacao;
use App\Services\Pedidos\StatusPedidoResolver;
use App\Services\Vendedores\NomeVendedorResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class PedidoAbertoExport implements FromQuery, WithHeadings, WithMapping, WithChunkReading
{
    private Collection $nomesPorCodVendedor;

    private readonly StatusPedidoResolver $status;

    public function __construct(private readonly Builder $query)
    {
        $this->status = new StatusPedidoResolver;

        // Inclui quem NAO tem conta no CRM (ex-funcionario, licitacao/SAC, e os baldes
        // do proprio TOTVS): sem isso a coluna Vendedor sai com o codigo cru para 27%
        // da base. O `?? $codigo` do `map()` e o ultimo degrau - ver o resolver.
        $this->nomesPorCodVendedor = (new NomeVendedorResolver)->todos();
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function headings(): array
    {
        return ['Pedido', 'Cliente', 'CNPJ', 'Vendedor', 'Data Pedido', 'Previsão Faturamento', 'Valor venda', 'Outras operações (R$)', 'Operações fora da venda', 'Status', 'Movimento no TOTVS', 'Movimento em', 'Itens'];
    }

    /** @param  Pedido  $pedido */
    public function map($pedido): array
    {
        return [
            $pedido->numero_pedido,
            $pedido->cliente?->razao_social,
            $pedido->cliente?->cnpj,
            $this->nomesPorCodVendedor[$pedido->cod_vendedor] ?? $pedido->cod_vendedor,
            optional($pedido->data_pedido)->format('d/m/Y'),
            optional($pedido->data_previsao_faturamento)->format('d/m/Y'),
            ...self::colunasDeOperacao($pedido),
            /*
             * ⚠️ O RÓTULO, nunca o valor do enum. A planilha vai para fora do
             * sistema e ninguém de fora sabe o que é `bloqueio_estoque`. Vem do
             * mesmo resolver que alimenta a tela, então os dois nunca divergem.
             *
             * Movimento não reconhecido não vira texto inventado: a célula fica
             * vazia e o texto cru do TOTVS aparece na coluna ao lado.
             */
            $this->status->rotulo($pedido->status),
            $pedido->historico_totvs,
            optional($pedido->historico_em)->format('d/m/Y H:i'),
            $pedido->itens_count,
        ];
    }

    /**
     * Venda, outras operações e quais são — do mesmo TipoOperacao::doPedido() da tela.
     *
     * @return array{0: float, 1: float, 2: string}
     */
    private static function colunasDeOperacao(Pedido $pedido): array
    {
        $op = TipoOperacao::doPedido($pedido);

        return [$op['valorVenda'], $op['valorOutros'], implode(', ', $op['operacoes'])];
    }

    public function chunkSize(): int
    {
        return 1000;
    }
}
