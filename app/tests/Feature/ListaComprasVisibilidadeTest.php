<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\ItemListaCompras;
use App\Models\Produto;
use App\Models\User;
use App\Services\ListaComprasService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Fechamento da Fase 5: nada da lista pessoal do Bruno (nem dos gastos pessoais dele) aparece
 * para a Ana na tela da lista, nas sugestões, no Painel ou no PDF; baixa automática numa
 * compra vinda de um envio.
 */
class ListaComprasVisibilidadeTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    private int $categoria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15');
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->categoria = Categoria::create(['nome' => 'Outros'])->id;
    }

    private function produto(string $nome, bool $acompanhado = false): Produto
    {
        return Produto::create(['nome' => $nome, 'categoria_id' => $this->categoria, 'unidade' => 'unid', 'entra_na_lista' => true, 'acompanhado' => $acompanhado]);
    }

    private function comprar(Produto $p, string $data, User $pagou, ?int $dono = null): void
    {
        $c = Compra::create(['data' => $data, 'pago_por_id' => $pagou->id, 'status' => 'confirmada', 'origem' => 'manual']);
        $c->itens()->create(['produto_id' => $p->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 77, 'dono_id' => $dono]);
    }

    public function test_lista_pessoal_do_outro_nao_aparece_em_lugar_nenhum()
    {
        $lista = app(ListaComprasService::class);
        // Pessoal do Bruno: item na lista dele e produto acompanhado comprado só por ele (vira sugestão para ele).
        $charuto = $this->produto('Charuto Secreto');
        $this->comprar($charuto, '2026-06-01', $this->bruno, $this->bruno->id);
        $lista->adicionar($this->bruno, $charuto, 2, pessoal: true);
        $whisky = $this->produto('Whisky Secreto', acompanhado: true);
        $this->comprar($whisky, '2026-06-01', $this->bruno, $this->bruno->id);
        $this->comprar($whisky, '2026-06-08', $this->bruno, $this->bruno->id);
        // Da casa: visível aos dois.
        $lista->adicionar($this->bruno, $this->produto('Arroz'), 1);

        $this->assertSame(['Whisky Secreto'], array_column($lista->sugestoes($this->bruno), 'produto'));

        // Tela da lista: itens, sugestões e o peso (usos) dos produtos na busca.
        $this->actingAs($this->ana)->get(route('lista.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->has('itens', 1)->where('itens.0.produto', 'Arroz')
                ->where('sugestoes', [])
                ->where('produtos', fn ($produtos) => collect($produtos)->whereIn('nome', ['Charuto Secreto', 'Whisky Secreto'])->sum('usos') === 0));

        // Painel.
        $this->get(route('dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('lista', ['casa' => 1, 'meus' => 0, 'custo_estimado' => 0, 'sugestoes' => 0]));

        // PDF.
        $html = view('lista.pdf', $lista->dadosPdf($this->ana))->render();
        $this->assertStringContainsString('Arroz', $html);
        $this->assertStringNotContainsString('Secreto', $html);
        $this->assertStringNotContainsString('R$ 77', $html);
        $this->get(route('lista.pdf'))->assertOk();

        // Ações: a sugestão do Bruno não entra pela Ana; o item dele não muda nem sai.
        $this->post(route('lista.sugestoes'), ['produto_ids' => [$whisky->id]])->assertRedirect();
        $item = ItemListaCompras::where('produto_id', $charuto->id)->sole();
        $this->put(route('lista.update', $item), ['quantidade' => 9])->assertForbidden();
        $this->delete(route('lista.destroy', $item))->assertForbidden();
        $this->assertSame(2, ItemListaCompras::count());
        $this->assertSame(2.0, (float) $item->fresh()->quantidade);

        // E a Ana pode ter o mesmo produto na lista dela, sem conflito.
        $this->post(route('lista.store'), ['produto_id' => $charuto->id, 'pessoal' => true])->assertSessionHasNoErrors();
        $this->assertSame(3, ItemListaCompras::count());
    }

    public function test_baixa_automatica_em_compra_vinda_de_envio()
    {
        $lista = app(ListaComprasService::class);
        $arroz = $this->produto('Arroz');
        $lista->adicionar($this->ana, $arroz, 1);
        $lista->adicionar($this->ana, $arroz, 1, pessoal: true);
        $lista->adicionar($this->bruno, $arroz, 1, pessoal: true);
        $envio = Envio::create([
            'tipo' => 'foto',
            'status' => Envio::AGUARDANDO_REVISAO,
            'enviado_por_id' => $this->ana->id,
            'pago_por_id' => $this->ana->id,
            'dados_extraidos' => ['data' => '2026-06-15', 'local' => 'Mercado', 'itens' => [['descricao' => 'ARROZ', 'quantidade' => 5, 'unidade' => 'kg', 'preco_total' => 30]]],
        ]);

        // Enquanto aguarda revisão, nada sai da lista.
        $this->assertSame(3, ItemListaCompras::count());

        $this->actingAs($this->ana)->post(route('compras.store'), [
            'data' => '2026-06-15',
            'local_nome' => 'Mercado',
            'pago_por_id' => $this->ana->id,
            'divisao_padrao' => 'repartido',
            'envio_id' => $envio->id,
            'itens' => [['produto_id' => $arroz->id, 'quant_embalagem' => 5, 'num_embalagens' => 1, 'preco_embalagem' => 30, 'divisao' => 'repartido', 'descricao_original' => 'ARROZ']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('foto', Compra::sole()->origem);
        $this->assertSame([$this->bruno->id], ItemListaCompras::pluck('user_id')->all());
    }
}
