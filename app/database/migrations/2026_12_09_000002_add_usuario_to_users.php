<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Login por usuário (fabio, joice) em vez de e-mail. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('usuario', 40)->nullable()->unique()->after('name');
        });

        DB::table('users')->whereNull('usuario')->update(['usuario' => DB::raw('LOWER(name)')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('usuario');
        });
    }
};
