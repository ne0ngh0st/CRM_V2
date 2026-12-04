<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrcamentoItem extends Model
{
    protected $table = 'orcamento_itens';

    protected $fillable = [
        'orcamento_id',
        'tipo_item',
        'cod_produto',
        'descricao',
        'quantidade',
        'valor_unitario',
        'valor_total',
        'preco_tabela',
        'calcula_ipi',
        'tipo_venda',
        'etiqueta_calc',
        'materia_prima_id',
    ];

    protected function casts(): array
    {
        return [
            'calcula_ipi' => 'boolean',
            'etiqueta_calc' => 'array',
            // 3 casas: o vendedor digita preço e quantidade assim (ex.: 0,125).
            // decimal(12,2) arredondava a terceira casa em silêncio. Migration 2026_10_16_170000.
            'quantidade' => 'decimal:3',
            'valor_unitario' => 'decimal:3',
            // 4 casas para acompanhar `produtos.preco_tabela` (decimal(12,4) vindo do TOTVS).
            // Sem cast, o MySQL devolvia string e a comparação de desconto ficava sujeita a
            // coerção implícita. Ver a migration 2026_09_03_090000.
            'preco_tabela' => 'decimal:4',
        ];
    }

    public function orcamento(): BelongsTo
    {
        return $this->belongsTo(Orcamento::class);
    }

    public function materiaPrima(): BelongsTo
    {
        return $this->belongsTo(EtiquetaMateriaPrima::class, 'materia_prima_id');
    }

    /**
     * O tipo de venda que vale para este item: o dele, ou o do orçamento quando vazio.
     * É o único jeito de ler o tipo de um item (payload do Portal, PDF, validação).
     */
    public function tipoVendaEfetivo(?Orcamento $orcamento = null): ?string
    {
        return $this->tipo_venda ?? ($orcamento ?? $this->orcamento)?->tipo_venda;
    }

    /**
     * Se o IPI (3,25% embutido no preço) incide sobre este item: só quando o
     * orçamento é modo "produto", o item não é etiqueta (etiqueta nunca tem IPI)
     * e o checkbox por linha está marcado.
     */
    public function participaIpi(string $tipoProdutoServico): bool
    {
        return $tipoProdutoServico === 'produto'
            && $this->tipo_item !== 'etiqueta'
            && (bool) $this->calcula_ipi;
    }
}
