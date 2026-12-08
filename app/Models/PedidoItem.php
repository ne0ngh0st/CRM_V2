<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PedidoItem extends Model
{
    protected $table = 'pedido_itens';

    protected $fillable = [
        'pedido_id',
        'cod_produto',
        'descricao',
        'nota_fiscal',
        'quantidade',
        'quantidade_liberada',
        'peso_liquido',
        'valor_unitario',
        'valor_total',
    ];

    // ⚠️ `tes`/`gera_financeiro` vêm do import do 232 (DB::table); `conta_venda` é escrito só
    // por App\Services\Pedidos\TipoOperacao::recalcular(). Nenhum dos três é fillable.

    protected function casts(): array
    {
        return [
            'gera_financeiro' => 'boolean',
            'conta_venda' => 'boolean',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }
}
