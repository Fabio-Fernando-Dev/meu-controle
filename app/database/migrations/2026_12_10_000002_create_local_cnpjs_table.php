<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** CNPJs aprendidos ao confirmar notas da SEFAZ: uma rede pode ter várias filiais. */
    public function up(): void
    {
        Schema::create('local_cnpjs', function (Blueprint $table) {
            $table->id();
            $table->string('cnpj', 14)->unique();
            $table->foreignId('local_id')->constrained('locais')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_cnpjs');
    }
};
