<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fotos e áudios enviados para virar compra (ver DESIGN.md, Fase 3).
 * A compra só é criada quando a pessoa confirma a revisão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envios', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 20); // foto, audio, assinatura
            $table->string('status', 20)->default('processando'); // processando, aguardando_revisao, falhou, concluido
            $table->foreignId('enviado_por_id')->constrained('users');
            $table->foreignId('pago_por_id')->nullable()->constrained('users');
            $table->foreignId('dono_padrao_id')->nullable()->constrained('users'); // nulo = Repartido
            $table->string('arquivo')->nullable(); // caminho temporário, apagado após o processamento
            $table->json('dados_extraidos')->nullable();
            $table->text('erro')->nullable();
            $table->string('chave_nfce', 44)->nullable()->index();
            $table->foreignId('compra_id')->nullable()->constrained('compras')->nullOnDelete();
            $table->timestamps();
            $table->index(['enviado_por_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envios');
    }
};
