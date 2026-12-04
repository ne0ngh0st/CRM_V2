<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tipo de venda POR ITEM (consumo / revenda / serviço), para o Portal receber o
 * `invoiceType` de cada produto (pedido da Laís, SIC, 2026-12-04).
 *
 * ⚠️ NULLABLE = herda o `orcamentos.tipo_venda`. É o caso comum (todos os itens iguais)
 * e mantém os orçamentos existentes exatamente como estavam. O tipo que vale para um item
 * é sempre `OrcamentoItem::tipoVendaEfetivo()`, nunca a coluna crua.
 *
 * ⚠️ Consumo e revenda no MESMO orçamento continuam proibidos (o Portal recusa com 409);
 * a regra mora em `Orcamento::tiposDeVendaConflitam()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orcamento_itens', function (Blueprint $table) {
            $table->enum('tipo_venda', ['consumo', 'revenda', 'servico'])->nullable()->after('calcula_ipi');
        });
    }

    public function down(): void
    {
        Schema::table('orcamento_itens', function (Blueprint $table) {
            $table->dropColumn('tipo_venda');
        });
    }
};
