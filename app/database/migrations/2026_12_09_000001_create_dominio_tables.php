<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabelas do domínio (ver DESIGN.md, seção 3).
 *
 * Convenção de divisão: `dono_id` nulo = Repartido (50/50);
 * preenchido = o item é todo daquela pessoa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('deve_trocar_senha')->default(true)->after('password');
        });

        Schema::create('categorias', function (Blueprint $table) {
            $table->id();
            $table->string('nome')->unique();
            $table->timestamps();
        });

        Schema::create('locais', function (Blueprint $table) {
            $table->id();
            $table->string('nome')->unique();
            $table->timestamps();
        });

        Schema::create('produtos', function (Blueprint $table) {
            $table->id();
            $table->string('nome')->unique();
            $table->foreignId('categoria_id')->constrained('categorias');
            $table->string('unidade', 10); // kg, l, unid, m, kWh, m²
            $table->boolean('entra_na_lista')->default(true); // falso para contas/serviços
            $table->boolean('acompanhado')->default(false); // entra nas sugestões por consumo
            $table->timestamps();
        });

        Schema::create('produto_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produto_id')->constrained('produtos')->cascadeOnDelete();
            $table->string('alias')->unique(); // normalizado (minúsculas, sem acento)
            $table->timestamps();
        });

        Schema::create('compras', function (Blueprint $table) {
            $table->id();
            $table->date('data');
            $table->foreignId('local_id')->nullable()->constrained('locais');
            $table->foreignId('pago_por_id')->constrained('users');
            $table->foreignId('dono_padrao_id')->nullable()->constrained('users'); // divisão padrão
            $table->string('chave_nfce', 44)->nullable()->unique();
            $table->unsignedSmallInteger('parcelas_total')->nullable(); // nulo = à vista
            $table->decimal('valor_total_parcelado', 12, 2)->nullable();
            $table->string('origem', 20)->default('manual'); // manual, importacao, foto, nfce, audio
            $table->string('status', 20)->default('confirmada'); // aguardando_revisao, confirmada
            $table->text('observacao')->nullable();
            $table->foreignId('criado_por_id')->nullable()->constrained('users');
            $table->timestamps();
            $table->index('data');
        });

        Schema::create('itens_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('compras')->cascadeOnDelete();
            $table->foreignId('produto_id')->constrained('produtos');
            $table->decimal('quant_embalagem', 12, 4)->default(1);
            $table->decimal('num_embalagens', 10, 3)->default(1);
            $table->decimal('preco_embalagem', 12, 2)->default(0); // à vista
            $table->decimal('preco_unitario', 14, 4)->nullable(); // preco_embalagem / quant_embalagem
            $table->decimal('preco_total', 12, 2)->default(0); // preco_embalagem * num_embalagens
            $table->decimal('desconto', 12, 4)->default(0); // rateio do desconto da nota
            $table->decimal('juros', 12, 4)->default(0); // rateio dos juros do parcelamento
            $table->foreignId('dono_id')->nullable()->constrained('users'); // nulo = Repartido
            $table->json('divisao_congelada')->nullable(); // {user_id: valor} — itens "Ponderado" importados
            $table->string('observacao')->nullable(); // ex.: marca
            $table->timestamps();
        });

        Schema::create('parcelas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compra_id')->constrained('compras')->cascadeOnDelete();
            $table->unsignedSmallInteger('numero');
            $table->date('vencimento');
            $table->decimal('valor', 12, 2);
            $table->timestamps();
            $table->unique(['compra_id', 'numero']);
            $table->index('vencimento');
        });

        Schema::create('assinaturas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produto_id')->constrained('produtos');
            $table->foreignId('local_id')->nullable()->constrained('locais');
            $table->foreignId('pago_por_id')->constrained('users');
            $table->foreignId('dono_id')->nullable()->constrained('users');
            $table->decimal('valor', 12, 2);
            $table->unsignedTinyInteger('dia_mes');
            $table->date('inicio');
            $table->date('ultimo_lancamento')->nullable();
            $table->boolean('ativa')->default(true);
            $table->timestamps();
        });

        Schema::create('transferencias', function (Blueprint $table) {
            $table->id();
            $table->date('data');
            $table->foreignId('de_id')->constrained('users');
            $table->foreignId('para_id')->constrained('users');
            $table->decimal('valor', 12, 2);
            $table->string('observacao')->nullable();
            $table->timestamps();
        });

        Schema::create('reembolsos', function (Blueprint $table) {
            $table->id();
            $table->date('data');
            $table->string('de_quem'); // terceiro que devolveu o dinheiro
            $table->foreignId('recebido_por_id')->constrained('users');
            $table->foreignId('dono_id')->nullable()->constrained('users'); // nulo = Repartido
            $table->decimal('valor', 12, 2);
            $table->string('observacao')->nullable();
            $table->timestamps();
        });

        Schema::create('lista_compras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produto_id')->constrained('produtos');
            $table->decimal('quantidade', 12, 4)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users'); // nulo = lista da casa
            $table->timestamps();
        });

        Schema::create('pendencias', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 40); // quase_duplicado, linha_incompleta, produto_conflitante, ...
            $table->string('origem')->nullable(); // ex.: "casa:Entradas!123"
            $table->text('mensagem');
            $table->json('dados')->nullable();
            $table->timestamp('resolvida_em')->nullable();
            $table->foreignId('resolvida_por_id')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::create('historico_alteracoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->morphs('auditavel');
            $table->string('acao', 20); // criou, alterou, excluiu
            $table->json('antes')->nullable();
            $table->json('depois')->nullable();
            $table->timestamps();
        });

        Schema::create('uso_api', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('compra_id')->nullable()->constrained('compras')->nullOnDelete();
            $table->string('tipo', 20); // foto, audio, texto
            $table->string('modelo');
            $table->unsignedInteger('tokens_entrada')->default(0);
            $table->unsignedInteger('tokens_saida')->default(0);
            $table->decimal('custo_usd', 10, 6)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach ([
            'uso_api', 'historico_alteracoes', 'pendencias', 'lista_compras', 'reembolsos',
            'transferencias', 'assinaturas', 'parcelas', 'itens_compra', 'compras',
            'produto_aliases', 'produtos', 'locais', 'categorias',
        ] as $tabela) {
            Schema::dropIfExists($tabela);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deve_trocar_senha');
        });
    }
};
