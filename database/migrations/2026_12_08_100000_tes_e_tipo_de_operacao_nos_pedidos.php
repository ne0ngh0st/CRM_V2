<?php

use App\Services\Pedidos\CadastroDeTes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TES no pedido: o 232 passou a trazer todas as saídas (2026-12-07), e não só venda.
 *
 * - `tes`: cadastro das TES de saída, carregado aqui mesmo a partir do JSON versionado
 *   (seeder não roda no deploy, e sem a tabela todo item cairia em "não classificada").
 * - `pedido_itens.tes`, `gera_financeiro`, `conta_venda`: o que cada item é e se conta.
 * - `pedidos.valor_outros`, `conta_venda`: `valor_total` passa a ser SÓ a venda, e todo
 *   consumidor de métrica (Painel, /metas, resumo diário, IA, BI) continua certo sem saber
 *   que existe TES. Ver App\Services\Pedidos\TipoOperacao.
 *
 * ⚠️ ALGORITHM=INSTANT explícito: `pedido_itens` tem ~1 M de linhas em produção. Coluna
 * nova no fim com default constante é instantânea no MySQL 8; se por algum motivo não
 * puder ser, o ALTER FALHA em vez de reconstruir a tabela com o sistema no ar.
 *
 * Os defaults (gera_financeiro = conta_venda = 1, valor_outros = 0) deixam o histórico
 * exatamente como estava: até 2026-12-07 o 232 só trazia linha com financeiro. Dezembro/26
 * — que já entrou com as remessas somadas — se corrige na próxima rodada do import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tes', function (Blueprint $table) {
            $table->string('codigo', 3)->primary();
            $table->string('cfop', 4)->nullable();
            $table->string('texto_padrao', 120)->nullable();
            $table->string('finalidade', 120)->nullable();
            $table->string('categoria', 30)->nullable();
            $table->timestamps();
        });

        CadastroDeTes::sincronizar(CadastroDeTes::doArquivo());

        $instant = DB::getDriverName() === 'mysql' ? ', ALGORITHM=INSTANT' : '';

        DB::statement('ALTER TABLE pedido_itens
            ADD COLUMN tes VARCHAR(3) NULL,
            ADD COLUMN gera_financeiro TINYINT(1) NOT NULL DEFAULT 1,
            ADD COLUMN conta_venda TINYINT(1) NOT NULL DEFAULT 1'.$instant);

        DB::statement('ALTER TABLE pedidos
            ADD COLUMN valor_outros DECIMAL(12,2) NOT NULL DEFAULT 0,
            ADD COLUMN conta_venda TINYINT(1) NOT NULL DEFAULT 1'.$instant);
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropColumn(['valor_outros', 'conta_venda']);
        });

        Schema::table('pedido_itens', function (Blueprint $table) {
            $table->dropColumn(['tes', 'gera_financeiro', 'conta_venda']);
        });

        Schema::dropIfExists('tes');
    }
};
