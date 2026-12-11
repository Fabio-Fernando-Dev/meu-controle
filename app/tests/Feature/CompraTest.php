<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\HistoricoAlteracao;
use App\Models\Produto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CompraTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    private Produto $arroz;

    private Produto $cafe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana', 'usuario' => 'ana']);
        $cat = Categoria::create(['nome' => 'Mercearia']);
        $this->arroz = Produto::create(['nome' => 'Arroz', 'categoria_id' => $cat->id, 'unidade' => 'kg']);
        $this->cafe = Produto::create(['nome' => 'Café', 'categoria_id' => $cat->id, 'unidade' => 'kg']);
    }

    private function dados(array $extra = [], ?array $itens = null): array
    {
        return array_merge([
            'data' => now()->toDateString(),
            'local_nome' => 'Mercado Novo',
            'pago_por_id' => $this->bruno->id,
            'divisao_padrao' => 'repartido',
            'desconto' => 0,
            'itens' => $itens ?? [
                ['produto_id' => $this->arroz->id, 'quant_embalagem' => 5, 'num_embalagens' => 1, 'preco_embalagem' => 30, 'divisao' => 'repartido'],
                ['produto_id' => $this->cafe->id, 'quant_embalagem' => 0.5, 'num_embalagens' => 2, 'preco_embalagem' => 35, 'divisao' => (string) $this->bruno->id],
            ],
        ], $extra);
    }

    public function test_cria_compra_com_rateio_de_desconto_e_juros_e_parcelas()
    {
        $this->actingAs($this->bruno)
            ->post(route('compras.store'), $this->dados([
                'desconto' => 10,
                'parcelas_total' => 3,
                'valor_total_parcelado' => 99,
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $compra = Compra::with('itens', 'parcelas', 'local')->sole();
        $this->assertSame('Mercado Novo', $compra->local->nome);
        // itens 30 + 70 = 100; desconto 10 → 3 e 7; juros 99 − 90 = 9 → 2,7 e 6,3
        [$arroz, $cafe] = $compra->itens->sortBy('preco_total')->values()->all();
        $this->assertEqualsWithDelta(3, (float) $arroz->desconto, 0.0001);
        $this->assertEqualsWithDelta(2.7, (float) $arroz->juros, 0.0001);
        $this->assertEqualsWithDelta(6.3, (float) $cafe->juros, 0.0001);
        $this->assertEqualsWithDelta(99, $compra->itens->sum(fn ($i) => $i->valorEfetivo()), 0.001);
        $this->assertSame([33.0, 33.0, 33.0], $compra->parcelas->map(fn ($p) => (float) $p->valor)->all());
        $this->assertSame(1, HistoricoAlteracao::where('acao', 'criou')->count());
    }

    public function test_quem_nao_pagou_ve_so_os_itens_da_casa()
    {
        $this->actingAs($this->bruno)->post(route('compras.store'), $this->dados());
        $compra = Compra::sole();

        $this->actingAs($this->ana)->get(route('compras.show', $compra))
            ->assertInertia(fn (Assert $p) => $p
                ->component('compras/Show')
                ->has('compra.itens_lista', 1)
                ->where('compra.itens_lista.0.produto', 'Arroz')
                ->where('compra.total', 30)
                ->where('compra.pode_editar', false));

        $this->actingAs($this->ana)->get(route('compras.edit', $compra))->assertForbidden();
        $this->actingAs($this->ana)->delete(route('compras.destroy', $compra))->assertForbidden();
        $this->actingAs($this->bruno)->get(route('compras.edit', $compra))->assertOk();
    }

    public function test_gasto_pessoal_e_invisivel_para_o_outro()
    {
        $bruno = (string) $this->bruno->id;
        $this->actingAs($this->bruno)->post(route('compras.store'), $this->dados(['divisao_padrao' => $bruno], [
            ['produto_id' => $this->cafe->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 20, 'divisao' => $bruno],
        ]))->assertSessionHasNoErrors();
        $compra = Compra::sole();

        $this->actingAs($this->ana)->get(route('compras.show', $compra))->assertNotFound();
        $this->actingAs($this->ana)->get(route('compras.index'))
            ->assertInertia(fn (Assert $p) => $p->has('compras.data', 0)->where('total', 0));
        $this->actingAs($this->ana)->get(route('compras.index', ['busca' => 'Café']))
            ->assertInertia(fn (Assert $p) => $p->has('compras.data', 0));
        $this->assertSame(0, HistoricoAlteracao::count());
    }

    public function test_nao_lanca_gasto_pessoal_de_outra_pessoa()
    {
        $ana = (string) $this->ana->id;
        $this->actingAs($this->bruno)->post(route('compras.store'), $this->dados(['pago_por_id' => $this->ana->id], [
            ['produto_id' => $this->cafe->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 20, 'divisao' => $ana],
        ]))->assertSessionHasErrors('pago_por_id');
    }

    public function test_cria_produto_e_rejeita_data_futura()
    {
        $novo = ['novo_produto' => ['nome' => 'Quinoa', 'categoria_id' => $this->arroz->categoria_id, 'unidade' => 'kg'], 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 12, 'divisao' => 'repartido'];

        $this->actingAs($this->ana)->post(route('compras.store'), $this->dados(['data' => now()->addDay()->toDateString()], [$novo]))
            ->assertSessionHasErrors('data');

        $this->actingAs($this->ana)->post(route('compras.store'), $this->dados([], [$novo]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('produtos', ['nome' => 'Quinoa', 'unidade' => 'kg']);
    }

    public function test_editar_e_excluir_compra_da_casa_registra_historico()
    {
        $this->actingAs($this->bruno)->post(route('compras.store'), $this->dados());
        $compra = Compra::sole();
        $dados = $this->dados(itens: [
            ['produto_id' => $this->arroz->id, 'quant_embalagem' => 5, 'num_embalagens' => 2, 'preco_embalagem' => 30, 'divisao' => 'repartido'],
        ]);

        $this->actingAs($this->bruno)->put(route('compras.update', $compra), $dados)->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(60, (float) $compra->itens()->sole()->preco_total, 0.001);

        // agora sem itens pessoais: a Ana pode excluir
        $this->actingAs($this->ana)->delete(route('compras.destroy', $compra))->assertRedirect(route('compras.index'));
        $this->assertSame(0, Compra::count());
        $this->assertSame(['criou', 'alterou', 'excluiu'], HistoricoAlteracao::orderBy('id')->pluck('acao')->all());
    }

    public function test_painel_e_cadastros_abrem()
    {
        $this->actingAs($this->bruno)->post(route('compras.store'), $this->dados());

        $this->actingAs($this->ana)->get(route('dashboard'))
            ->assertInertia(fn (Assert $p) => $p
                ->component('Dashboard')
                ->where('saldo.devedor.nome', 'Ana')
                ->where('saldo.valor', 15)
                ->has('ultimas', 1));

        $this->actingAs($this->ana)->get(route('compras.create'))
            ->assertInertia(fn (Assert $p) => $p->component('compras/Form')->has('produtos', 2));
    }

    public function test_transferencia_entra_no_saldo()
    {
        $this->actingAs($this->bruno)->post(route('compras.store'), $this->dados());
        $this->actingAs($this->ana)->post(route('transferencias.store'), [
            'data' => now()->toDateString(), 'de_id' => $this->ana->id, 'para_id' => $this->bruno->id, 'valor' => 15,
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->bruno)->get(route('dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('saldo.valor', 0));
    }

    public function test_reembolso_pessoal_so_quem_recebeu()
    {
        $this->actingAs($this->bruno)->post(route('reembolsos.store'), [
            'data' => now()->toDateString(), 'de_quem' => 'Loja', 'recebido_por_id' => $this->ana->id,
            'dono_id' => $this->ana->id, 'valor' => 10,
        ])->assertForbidden();
    }
}
