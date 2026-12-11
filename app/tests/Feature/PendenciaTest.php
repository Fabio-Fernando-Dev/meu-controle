<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Pendencia;
use App\Models\Produto;
use App\Models\Reembolso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PendenciaTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana', 'usuario' => 'ana']);
    }

    private function reembolsoRepetido(): Pendencia
    {
        return Pendencia::create([
            'tipo' => 'quase_duplicado', 'origem' => 'pessoal:Entradas!10', 'mensagem' => 'Reembolso repetido',
            'dono_id' => $this->bruno->id,
            'dados' => ['data' => '2026-04-05', 'local' => 'Tia', 'pagou' => 'Bruno', 'divisao' => 'Bruno', 'total' => -200, 'produto' => 'Acerto'],
        ]);
    }

    public function test_pendencia_pessoal_so_o_dono_ve_e_resolve()
    {
        $p = $this->reembolsoRepetido();

        $this->actingAs($this->ana)->get(route('pendencias.index'))
            ->assertInertia(fn (Assert $page) => $page->component('pendencias/Index')->has('pendencias', 0));
        $this->actingAs($this->ana)->post(route('pendencias.resolver', $p), ['acao' => 'manter'])->assertNotFound();
        $this->actingAs($this->ana)->get(route('compras.create', ['pendencia' => $p->id]))->assertNotFound();

        $this->actingAs($this->bruno)->get(route('pendencias.index'))
            ->assertInertia(fn (Assert $page) => $page->has('pendencias', 1)->where('pendencias.0.variante', 'reembolso'));
    }

    public function test_lancar_reembolso_repetido()
    {
        $p = $this->reembolsoRepetido();

        $this->actingAs($this->bruno)->post(route('pendencias.resolver', $p), ['acao' => 'lancar_reembolso'])
            ->assertSessionHasNoErrors();

        $r = Reembolso::sole();
        $this->assertSame('Tia', $r->de_quem);
        $this->assertSame($this->bruno->id, $r->dono_id);
        $this->assertEqualsWithDelta(200, (float) $r->valor, 0.001);
        $this->assertSame('lancar_reembolso', $p->refresh()->resolucao);

        // não resolve duas vezes
        $this->actingAs($this->bruno)->post(route('pendencias.resolver', $p), ['acao' => 'manter'])->assertStatus(409);
    }

    public function test_acao_invalida_para_o_tipo_e_reabrir()
    {
        $p = $this->reembolsoRepetido();
        $this->actingAs($this->bruno)->post(route('pendencias.resolver', $p), ['acao' => 'usar_alternativa'])
            ->assertSessionHasErrors('acao');

        $this->actingAs($this->bruno)->post(route('pendencias.resolver', $p), ['acao' => 'manter']);
        $this->actingAs($this->bruno)->post(route('pendencias.reabrir', $p));
        $this->assertNull($p->refresh()->resolvida_em);
    }

    public function test_usar_cadastro_alternativo_do_produto()
    {
        $cat = Categoria::create(['nome' => 'Alimentação']);
        $broa = Produto::create(['nome' => 'Broa', 'categoria_id' => $cat->id, 'unidade' => 'kg']);
        $p = Pendencia::create([
            'tipo' => 'produto_conflitante', 'origem' => 'casa:Itens!1042', 'mensagem' => 'Broa duas vezes',
            'dados' => ['produto_id' => $broa->id, 'alternativa' => ['categoria' => 'Padaria', 'unidade' => 'unid']],
        ]);

        $this->actingAs($this->ana)->post(route('pendencias.resolver', $p), ['acao' => 'usar_alternativa']);

        $broa->refresh()->load('categoria');
        $this->assertSame('unid', $broa->unidade);
        $this->assertSame('Padaria', $broa->categoria->nome);
    }

    public function test_lancar_compra_a_partir_da_pendencia()
    {
        $cat = Categoria::create(['nome' => 'Contas']);
        $internet = Produto::create(['nome' => 'Serviço de Internet', 'categoria_id' => $cat->id, 'unidade' => 'unid']);
        $linha = ['data' => '2026-01-23', 'local' => 'GGNet', 'pagou' => 'Bruno', 'total' => 130.79, 'quant' => 1, 'produto' => 'Serviço de Internet', 'divisao' => 'Bruno', 'tipo' => 'Contas'];
        $p = Pendencia::create([
            'tipo' => 'quase_duplicado', 'origem' => 'pessoal:Entradas!3021', 'mensagem' => 'Internet parecida',
            'dono_id' => $this->bruno->id,
            'dados' => ['casa' => [...$linha, 'total' => 119.9, 'divisao' => 'Repartido'], 'pessoal' => $linha],
        ]);

        $this->actingAs($this->bruno)->get(route('compras.create', ['pendencia' => $p->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pendencia.id', $p->id)
                ->where('inicial.pago_por_id', $this->bruno->id)
                ->where('inicial.divisao_padrao', (string) $this->bruno->id)
                ->where('inicial.itens.0.produto_id', $internet->id)
                ->where('inicial.itens.0.preco_embalagem', 130.79));

        $this->actingAs($this->bruno)->post(route('compras.store'), [
            'data' => '2026-01-23', 'local_nome' => 'GGNet', 'pago_por_id' => $this->bruno->id,
            'divisao_padrao' => (string) $this->bruno->id, 'pendencia_id' => $p->id,
            'itens' => [['produto_id' => $internet->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 130.79, 'divisao' => (string) $this->bruno->id]],
        ])->assertRedirect(route('pendencias.index'));

        $this->assertSame(1, Compra::count());
        $this->assertSame('lancada', $p->refresh()->resolucao);
    }
}
