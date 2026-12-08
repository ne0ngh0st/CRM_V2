<?php

use App\Services\PowerBi\ViewsBi;
use Illuminate\Database\Migrations\Migration;

/**
 * As duas views de pedidos do BI passam a trazer só item de VENDA (`conta_venda = 1`):
 * desde 2026-12-07 o 232 traz remessa, transferência e bonificação, e as medidas do
 * relatório somam tudo. A SQL mora em `ViewsBi`; aqui só se recria.
 */
return new class extends Migration
{
    public function up(): void
    {
        ViewsBi::recriar();
    }

    public function down(): void
    {
        ViewsBi::recriar();
    }
};
