<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pendencias', function (Blueprint $table) {
            // nulo = visível aos dois; preenchido = só o dono vê (veio da planilha pessoal)
            $table->foreignId('dono_id')->nullable()->after('dados')->constrained('users');
            $table->string('resolucao', 40)->nullable()->after('resolvida_por_id');
        });

        // Pendências já importadas da planilha pessoal (exceto conflitos do catálogo, que é compartilhado).
        $fabio = DB::table('users')->where('usuario', 'fabio')->value('id');
        if ($fabio) {
            DB::table('pendencias')
                ->where('origem', 'like', 'pessoal:%')
                ->where('tipo', '<>', 'produto_conflitante')
                ->update(['dono_id' => $fabio]);
        }

        // Conflitos dentro da própria planilha da casa (ex.: "Broa") diziam "na pessoal".
        foreach (DB::table('pendencias')->where('tipo', 'produto_conflitante')->where('origem', 'like', 'casa:%')->get() as $p) {
            if (preg_match('/^Produto "(.+)" está como (.+) na planilha da casa e como (.+) na pessoal\./u', $p->mensagem, $m)) {
                $linha = substr($p->origem, strrpos($p->origem, '!') + 1);
                DB::table('pendencias')->where('id', $p->id)->update([
                    'mensagem' => "Produto \"{$m[1]}\" aparece duas vezes na planilha da casa: primeiro como {$m[2]} e, na linha {$linha}, como {$m[3]}. Ficou o primeiro.",
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('pendencias', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dono_id');
            $table->dropColumn('resolucao');
        });
    }
};
