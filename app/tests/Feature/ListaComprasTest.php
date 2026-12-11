<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\ItemListaCompras;
use App\Models\Local;
use App\Models\Produto;
use App\Models\User;
use App\Services\ListaComprasService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ListaComprasTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    private ListaComprasService $lista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->lista = app(ListaComprasService::class);
    }

    private function produto(string $nome, bool $entraNaLista = true): Produto
    {
        $categoria = Categoria::firstOrCreate(['nome' => 'Outros'])->id;

        return Produto::create(['nome' => $nome, 'categoria_id' => $categoria, 'unidade' => 'kg', 'entra_na_lista' => $entraNaLista]);
    }

    private function nomesVisiveis(User $user): array
    {
        return ItemListaCompras::visivelPara($user)->with('produto')->get()
            ->pluck('produto.nome')->sort()->values()->all();
    }

    public function test_casa_visivel_aos_dois_e_pessoal_so_ao_dono()
    {
        $this->lista->adicionar($this->ana, $this->produto('Arroz'), 2);
        $this->lista->adicionar($this->bruno, $this->produto('Vinho'), 1, pessoal: true);
        $this->lista->adicionar($this->ana, $this->produto('Esmalte'), null, pessoal: true);

        $this->assertSame(['Arroz', 'Vinho'], $this->nomesVisiveis($this->bruno));
        $this->assertSame(['Arroz', 'Esmalte'], $this->nomesVisiveis($this->ana));

        $arroz = ItemListaCompras::daLista(null)->sole();
        $this->assertTrue($arroz->ehDaCasa());
        $this->assertSame(2.0, (float) $arroz->quantidade);
        $this->assertSame(['Vinho'], ItemListaCompras::daLista($this->bruno->id)->with('produto')->get()->pluck('produto.nome')->all());
    }

    public function test_produto_nao_se_repete_na_mesma_lista()
    {
        $arroz = $this->produto('Arroz');
        $this->lista->adicionar($this->bruno, $arroz, 1);
        // Mesmo produto em outras listas: pode.
        $this->lista->adicionar($this->bruno, $arroz, 1, pessoal: true);
        $this->lista->adicionar($this->ana, $arroz, 1, pessoal: true);

        foreach ([[$this->ana, false], [$this->bruno, true]] as [$user, $pessoal]) {
            try {
                $this->lista->adicionar($user, $arroz, 3, $pessoal);
                $this->fail('Produto repetido aceito.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('já está', $e->errors()['produto_id'][0]);
            }
        }
        $this->assertSame(3, ItemListaCompras::count());

        // O banco também recusa, inclusive na lista da casa (user_id nulo).
        $this->expectException(QueryException::class);
        ItemListaCompras::create(['produto_id' => $arroz->id, 'quantidade' => 1, 'user_id' => null]);
    }

    public function test_contas_e_servicos_ficam_fora()
    {
        $this->expectException(ValidationException::class);
        try {
            $this->lista->adicionar($this->bruno, $this->produto('Energia Elétrica', entraNaLista: false), 1);
        } finally {
            $this->assertSame(0, ItemListaCompras::count());
        }
    }

    public function test_quantidade_vazia_aceita_e_zero_recusado()
    {
        $item = $this->lista->adicionar($this->bruno, $this->produto('Arroz'), null);
        $this->assertNull($item->quantidade);

        $this->lista->mudarQuantidade($this->ana, $item, 1.5);
        $this->assertSame(1.5, (float) $item->fresh()->quantidade);

        $this->expectException(ValidationException::class);
        $this->lista->mudarQuantidade($this->bruno, $item, 0);
    }

    private function comprar(Produto $produto, string $data, float $quant, float $preco, User $pagou, ?int $dono = null, string $status = 'confirmada', float $desconto = 0): void
    {
        $local = Local::firstOrCreate(['nome' => 'Mercado'])->id;
        $c = Compra::create(['data' => $data, 'pago_por_id' => $pagou->id, 'status' => $status, 'origem' => 'manual', 'local_id' => $local]);
        $c->itens()->create(['produto_id' => $produto->id, 'quant_embalagem' => $quant, 'num_embalagens' => 1, 'preco_embalagem' => $preco, 'dono_id' => $dono, 'desconto' => $desconto]);
    }

    public function test_tela_mostra_ultimo_preco_visivel_e_custo_estimado()
    {
        $arroz = $this->produto('Arroz');
        $this->comprar($arroz, '2026-05-01', 5, 20, $this->ana);
        $this->comprar($arroz, '2026-06-01', 2, 12, $this->ana, desconto: 2); // 5,00/kg à vista
        $this->comprar($arroz, '2026-06-05', 1, 0, $this->ana); // brinde: fora
        $this->comprar($arroz, '2026-06-10', 1, 99, $this->bruno, $this->bruno->id); // pessoal do Bruno: Ana não vê
        $this->comprar($arroz, '2026-06-20', 1, 50, $this->ana, status: 'aguardando_revisao');
        $feijao = $this->produto('Feijão');
        $this->lista->adicionar($this->ana, $arroz, 3);
        $this->lista->adicionar($this->ana, $feijao, null);
        $this->lista->adicionar($this->bruno, $this->produto('Vinho'), 1, pessoal: true);
        $this->produto('Energia Elétrica', entraNaLista: false);

        $this->actingAs($this->ana)->get(route('lista.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('lista/Index')
                ->has('itens', 2)
                ->where('itens.0.produto', 'Arroz')
                ->where('itens.0.casa', true)
                ->where('itens.0.ultimo.data', '2026-06-01')
                ->where('itens.0.ultimo.preco_unitario', 5)
                ->where('itens.0.custo_estimado', 15)
                ->where('itens.1.produto', 'Feijão')
                ->where('itens.1.ultimo', null)
                ->where('itens.1.custo_estimado', null)
                ->where('produtos', fn ($produtos) => collect($produtos)->pluck('nome')->sort()->values()->all() === ['Arroz', 'Feijão', 'Vinho']));

        // Bruno vê a compra pessoal dele; quantidade vazia usa a da última compra.
        $this->lista->mudarQuantidade($this->bruno, ItemListaCompras::daLista(null)->where('produto_id', $arroz->id)->sole(), null);
        $this->actingAs($this->bruno)->get(route('lista.index'))
            ->assertInertia(fn (Assert $p) => $p->has('itens', 3)
                ->where('itens.0.ultimo.preco_unitario', 99)
                ->where('itens.0.custo_estimado', 99)
                ->where('itens.2.produto', 'Vinho')
                ->where('itens.2.casa', false));
    }

    public function test_rotas_adicionar_mudar_e_remover()
    {
        $arroz = $this->produto('Arroz');
        $this->actingAs($this->ana)->post(route('lista.store'), ['produto_id' => $arroz->id, 'quantidade' => 2, 'pessoal' => true])
            ->assertRedirect(route('lista.index'));
        $item = ItemListaCompras::sole();
        $this->assertSame($this->ana->id, $item->user_id);

        $this->post(route('lista.store'), ['produto_id' => $arroz->id, 'pessoal' => true])->assertSessionHasErrors('produto_id');
        $this->post(route('lista.store'), ['produto_id' => $arroz->id, 'quantidade' => 0])->assertSessionHasErrors('quantidade');

        $this->put(route('lista.update', $item), ['quantidade' => 4.5])->assertRedirect(route('lista.index'));
        $this->assertSame(4.5, (float) $item->fresh()->quantidade);

        // Bruno não mexe no item pessoal da Ana.
        $this->actingAs($this->bruno)->put(route('lista.update', $item), ['quantidade' => 1])->assertForbidden();
        $this->delete(route('lista.destroy', $item))->assertForbidden();
        $this->assertSame(1, ItemListaCompras::count());

        $this->actingAs($this->ana)->delete(route('lista.destroy', $item))->assertRedirect(route('lista.index'));
        $this->assertSame(0, ItemListaCompras::count());

        $this->post(route('logout'));
        $this->get(route('lista.index'))->assertRedirect(route('login'));
    }

    private function acompanhado(string $nome, bool $entraNaLista = true): Produto
    {
        $p = $this->produto($nome, $entraNaLista);
        $p->update(['acompanhado' => true]);

        return $p;
    }

    public function test_sugestoes_pelo_ritmo_de_consumo()
    {
        $this->travelTo('2026-06-15');
        $arroz = $this->acompanhado('Arroz'); // a cada 10 dias, próxima em 6 dias
        $this->comprar($arroz, '2026-06-01', 2, 10, $this->ana);
        $this->comprar($arroz, '2026-06-11', 4, 20, $this->ana);
        $cafe = $this->acompanhado('Café'); // atrasado há 6 dias, ainda não parado
        $this->comprar($cafe, '2026-05-20', 1, 10, $this->bruno);
        $this->comprar($cafe, '2026-05-30', 1, 10, $this->bruno);
        $feijao = $this->acompanhado('Feijão'); // parado: 40 dias sem comprar > 2 × 5
        $this->comprar($feijao, '2026-05-01', 1, 10, $this->bruno);
        $this->comprar($feijao, '2026-05-06', 1, 10, $this->bruno);
        $leite = $this->acompanhado('Leite'); // já está na lista
        $this->comprar($leite, '2026-06-10', 1, 5, $this->ana);
        $this->comprar($leite, '2026-06-14', 1, 5, $this->ana);
        $this->lista->adicionar($this->ana, $leite, 2);
        $oleo = $this->acompanhado('Óleo'); // próxima em 29 dias
        $this->comprar($oleo, '2026-05-15', 1, 9, $this->bruno);
        $this->comprar($oleo, '2026-06-14', 1, 9, $this->bruno);
        $vinho = $this->acompanhado('Vinho'); // pessoal do Bruno: vai para a lista dele
        $this->comprar($vinho, '2026-06-05', 1, 50, $this->bruno, $this->bruno->id);
        $this->comprar($vinho, '2026-06-12', 1, 50, $this->bruno, $this->bruno->id);
        $gas = $this->acompanhado('Gás', entraNaLista: false); // conta/serviço
        $this->comprar($gas, '2026-06-01', 1, 120, $this->bruno);
        $this->comprar($gas, '2026-06-10', 1, 120, $this->bruno);
        $sabao = $this->produto('Sabão'); // não acompanhado
        $this->comprar($sabao, '2026-06-01', 1, 5, $this->bruno);
        $this->comprar($sabao, '2026-06-10', 1, 5, $this->bruno);

        $bruno = $this->lista->sugestoes($this->bruno);
        $this->assertSame(['Café', 'Vinho', 'Arroz'], array_column($bruno, 'produto'));
        $this->assertSame([-6, 4, 6], array_column($bruno, 'dias_para_proxima'));
        $this->assertSame([true, false, true], array_column($bruno, 'casa'));
        $this->assertSame(3.0, $bruno[2]['quantidade']); // média de 2 e 4
        $this->assertSame(['Café', 'Arroz'], array_column($this->lista->sugestoes($this->ana), 'produto'));

        // A Ana adiciona todas; ids de fora das sugestões (Feijão, Vinho) são ignorados.
        $this->actingAs($this->ana)->post(route('lista.sugestoes'), ['produto_ids' => [$cafe->id, $arroz->id, $feijao->id, $vinho->id]])
            ->assertRedirect(route('lista.index'));
        $this->assertSame(['Arroz', 'Café', 'Leite'], ItemListaCompras::daLista(null)->with('produto')->get()->pluck('produto.nome')->sort()->values()->all());
        $this->assertSame(3.0, (float) ItemListaCompras::where('produto_id', $arroz->id)->value('quantidade'));
        $this->assertSame([], $this->lista->sugestoes($this->ana));

        // Para o Bruno só sobra o Vinho, que vai para a lista pessoal dele; não repete.
        $this->actingAs($this->bruno)->get(route('lista.index'))
            ->assertInertia(fn (Assert $p) => $p->has('sugestoes', 1)->where('sugestoes.0.produto', 'Vinho'));
        $this->assertSame(1, $this->lista->adicionarSugestoes($this->bruno, [$vinho->id]));
        $this->assertSame(0, $this->lista->adicionarSugestoes($this->bruno, [$vinho->id]));
        $this->assertSame($this->bruno->id, ItemListaCompras::where('produto_id', $vinho->id)->value('user_id'));
        $this->assertSame([], $this->lista->sugestoes($this->bruno));
    }

    public function test_baixa_automatica_ao_salvar_compra_nova()
    {
        $arroz = $this->produto('Arroz');
        $feijao = $this->produto('Feijão');
        $leite = $this->produto('Leite');
        $this->lista->adicionar($this->bruno, $arroz, 1);
        $this->lista->adicionar($this->bruno, $arroz, 1, pessoal: true);
        $this->lista->adicionar($this->ana, $arroz, 1, pessoal: true);
        $this->lista->adicionar($this->bruno, $feijao, 1);
        $this->lista->adicionar($this->bruno, $leite, 1);

        $item = fn (Produto $p) => ['produto_id' => $p->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 10, 'divisao' => 'repartido'];
        $compra = ['data' => '2026-06-01', 'local_nome' => 'Mercado', 'pago_por_id' => $this->ana->id, 'divisao_padrao' => 'repartido'];

        // A Ana paga Arroz e Feijão: saem da lista da casa e da pessoal dela; a do Bruno fica.
        $this->actingAs($this->ana)->post(route('compras.store'), $compra + ['itens' => [$item($arroz), $item($feijao)]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $restantes = ItemListaCompras::with('produto')->get()->map(fn ($i) => $i->produto->nome.':'.($i->user_id ?? 'casa'))->sort()->values()->all();
        $this->assertSame(['Arroz:'.$this->bruno->id, 'Leite:casa'], $restantes);

        // Editar a compra (acrescentando Leite) não mexe na lista.
        $this->put(route('compras.update', Compra::sole()), $compra + ['itens' => [$item($arroz), $item($feijao), $item($leite)]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, ItemListaCompras::count());

        // O Bruno paga Arroz: sai da pessoal dele.
        $this->actingAs($this->bruno)->post(route('compras.store'), ['pago_por_id' => $this->bruno->id] + $compra + ['itens' => [$item($arroz)]])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Leite'], ItemListaCompras::with('produto')->get()->pluck('produto.nome')->all());
    }

    public function test_pdf_com_casa_e_pessoais_de_quem_gera()
    {
        $this->travelTo('2026-06-15 10:30');
        $hortifruti = Categoria::create(['nome' => 'Hortifruti'])->id;
        $banana = Produto::create(['nome' => 'Banana Nanica', 'categoria_id' => $hortifruti, 'unidade' => 'kg', 'entra_na_lista' => true]);
        $arroz = $this->produto('Arroz');
        $this->comprar($banana, '2026-06-01', 2, 12, $this->ana); // R$ 6,00/kg
        $this->lista->adicionar($this->ana, $banana, 1.5);
        $this->lista->adicionar($this->ana, $arroz, null);
        $this->lista->adicionar($this->bruno, $this->produto('Vinho Tinto'), 1, pessoal: true);
        $this->lista->adicionar($this->ana, $this->produto('Esmalte Rosa'), 2, pessoal: true);

        // O que vai para o PDF: casa + pessoais de quem gera, por categoria.
        $dados = $this->lista->dadosPdf($this->ana);
        $this->assertSame(['Hortifruti', 'Outros'], array_keys($dados['grupos']));
        $this->assertSame(['Arroz', 'Esmalte Rosa'], array_column($dados['grupos']['Outros'], 'produto'));
        $this->assertSame(9.0, $dados['total']);
        $this->assertSame(3, $dados['quantidadeItens']);
        $this->assertSame(2, $dados['semPreco']);

        $html = view('lista.pdf', $dados)->render();
        foreach (['Ana', '15/06/2026 10:30', 'Hortifruti', 'Banana Nanica', '1,5 kg', 'R$ 6,00/kg', 'R$ 9,00', 'Esmalte Rosa', 'meu'] as $texto) {
            $this->assertStringContainsString($texto, $html);
        }
        $this->assertStringNotContainsString('Vinho Tinto', $html);
        $this->assertStringContainsString('Vinho Tinto', view('lista.pdf', $this->lista->dadosPdf($this->bruno))->render());

        // A rota devolve um PDF de verdade.
        $r = $this->actingAs($this->ana)->get(route('lista.pdf'))->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('lista-de-compras-2026-06-15.pdf', $r->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $r->getContent());

        // Lista vazia também gera.
        ItemListaCompras::query()->delete();
        $this->assertStringContainsString('A lista está vazia.', view('lista.pdf', $this->lista->dadosPdf($this->ana))->render());
        $this->get(route('lista.pdf'))->assertOk();
    }

    public function test_quantidade_sugerida_pela_mediana_com_inteiros_em_unid()
    {
        $this->travelTo('2026-06-15');
        $farinha = $this->acompanhado('Farinha'); // kg: 5, 10, 5 → mediana 5 (a média seria 6,667)
        foreach (['2026-06-01' => 5, '2026-06-06' => 10, '2026-06-11' => 5] as $data => $q) {
            $this->comprar($farinha, $data, $q, 10, $this->ana);
        }
        $esponja = $this->acompanhado('Esponja');
        $esponja->update(['unidade' => 'unid']); // 2, 10, 3 → mediana 3
        foreach (['2026-06-01' => 2, '2026-06-05' => 10, '2026-06-09' => 3] as $data => $q) {
            $this->comprar($esponja, $data, $q, 10, $this->ana);
        }
        $lampada = $this->acompanhado('Lâmpada');
        $lampada->update(['unidade' => 'unid']); // 1, 2 → mediana 1,5 → 2 inteiras
        $this->comprar($lampada, '2026-06-07', 1, 10, $this->ana);
        $this->comprar($lampada, '2026-06-12', 2, 10, $this->ana);

        $q = array_column($this->lista->sugestoes($this->ana), 'quantidade', 'produto');
        $this->assertSame(['Esponja' => 3.0, 'Farinha' => 5.0, 'Lâmpada' => 2.0], $q);
    }

    public function test_cartao_do_painel()
    {
        $this->travelTo('2026-06-15');
        $arroz = $this->produto('Arroz');
        $this->comprar($arroz, '2026-06-01', 2, 10, $this->ana); // R$ 5,00/kg
        $this->lista->adicionar($this->ana, $arroz, 3);
        $this->lista->adicionar($this->ana, $this->produto('Esmalte'), 1, pessoal: true);
        $this->lista->adicionar($this->bruno, $this->produto('Vinho'), 1, pessoal: true);
        $cafe = $this->acompanhado('Café'); // atrasado: vira sugestão
        $this->comprar($cafe, '2026-05-30', 1, 10, $this->bruno);
        $this->comprar($cafe, '2026-06-09', 1, 10, $this->bruno);

        $this->actingAs($this->ana)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('lista', ['casa' => 1, 'meus' => 1, 'custo_estimado' => 15, 'sugestoes' => 1]));
        $this->actingAs($this->bruno)->get(route('dashboard'))
            ->assertInertia(fn (Assert $p) => $p->where('lista.casa', 1)->where('lista.meus', 1));
    }

    public function test_item_pessoal_do_outro_nao_pode_ser_mexido()
    {
        $casa = $this->lista->adicionar($this->bruno, $this->produto('Arroz'), 1);
        $vinho = $this->lista->adicionar($this->bruno, $this->produto('Vinho'), 1, pessoal: true);

        foreach ([fn () => $this->lista->mudarQuantidade($this->ana, $vinho, 2), fn () => $this->lista->remover($this->ana, $vinho)] as $acao) {
            try {
                $acao();
                $this->fail('Ana mexeu no item pessoal do Bruno.');
            } catch (AuthorizationException) {
            }
        }
        $this->assertSame(1.0, (float) $vinho->fresh()->quantidade);

        // Item da casa: qualquer um remove; o dono remove o pessoal.
        $this->lista->remover($this->ana, $casa);
        $this->lista->remover($this->bruno, $vinho);
        $this->assertSame(0, ItemListaCompras::count());
    }
}
