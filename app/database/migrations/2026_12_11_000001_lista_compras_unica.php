<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Produto não se repete na mesma lista (ver DESIGN.md, Fase 5, passo 1).
 *
 * Numa chave única, `user_id` nulo (lista da casa) nunca colide com outro nulo;
 * por isso a chave usa a coluna calculada `lista` = user_id, ou 0 na lista da casa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lista_compras', function (Blueprint $table) {
            $table->unsignedBigInteger('lista')->virtualAs('coalesce(user_id, 0)');
            $table->unique(['produto_id', 'lista']);
        });
    }

    public function down(): void
    {
        Schema::table('lista_compras', function (Blueprint $table) {
            $table->index('produto_id'); // a chave estrangeira precisa de um índice próprio
            $table->dropUnique(['produto_id', 'lista']);
            $table->dropColumn('lista');
        });
    }
};
