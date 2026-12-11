<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\ItemCompra;
use App\Models\Produto;
use App\Models\ProdutoAlias;
use App\Models\User;
use App\Services\CasadorProdutos;
use App\Services\Claude\DadosLidos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CasamentoProdutosTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private Categoria $mercearia;

    private Categoria $hortifruti;

    private Categoria $frios;

    /** @var array<string, Produto> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        $this->mercearia = Categoria::create(['nome' => 'Mercearia']);
        $this->hortifruti = Categoria::create(['nome' => 'Hortifrúti']);
        $this->frios = Categoria::create(['nome' => 'Frios e laticínios']);

        foreach ([
            ['Arroz', $this->mercearia, 'kg'],
            ['Sal', $this->mercearia, 'kg'],
            ['Feijão', $this->mercearia, 'kg'],
            ['Salsicha', $this->frios, 'kg'],
            ['Leite', $this->frios, 'l'],
            ['Doce de leite', $this->mercearia, 'unid'],
            ['Cebola', $this->hortifruti, 'kg'],
            ['Banana', $this->hortifruti, 'kg'],
            ['Iogurte', $this->frios, 'unid'],
        ] as [$nome, $cat, $un]) {
            $this->p[$nome] = Produto::create(['nome' => $nome, 'categoria_id' => $cat->id, 'unidade' => $un]);
        }
    }

    private function casar(string $descricao): array
    {
        return (new CasadorProdutos)->casar($descricao);
    }

    public function test_nome_identico_e_casamento_certo()
    {
        $r = $this->casar('  FEIJAO ');

        $this->assertSame($this->p['Feijão']->id, $r['produto_id']);
        $this->assertTrue($r['certo']);
    }

    public function test_abreviacao_marca_e_medidas_viram_sugestao()
    {
        foreach ([
            'SALS HOT DOG SADIA 500G' => 'Salsicha',
            'Cebola Vardesul 1kg' => 'Cebola',
            'ARROZ TIPO 1 TIO JOAO 5KG' => 'Arroz',
            'BANANAS CATURRA KG' => 'Banana',
            'IOGURTE NATURAL BATAVO 170G' => 'Iogurte',
            'DOCE DE LEITE ITAMBE 400G' => 'Doce de leite',
            'LEITE INTEGRAL TIROL 1L' => 'Leite',
            'Iogute morango' => 'Iogurte', // erro de digitação
        ] as $descricao => $esperado) {
            $r = $this->casar($descricao);
            $this->assertSame($this->p[$esperado]->id, $r['produto_id'], "{$descricao} deveria casar com {$esperado}");
            $this->assertFalse($r['certo']);
        }
    }

    public function test_palavra_curta_do_produto_nao_casa_com_palavra_maior_da_nota()
    {
        // "Sal" não é abreviação de "Salgadinho".
        $r = $this->casar('SALGADINHO ELMA CHIPS 90G');

        $this->assertNull($r['produto_id']);
    }

    public function test_nada_parecido_vira_produto_novo()
    {
        $r = $this->casar('DETERGENTE YPE 500ML');

        $this->assertNull($r['produto_id']);
        $this->assertNull($r['categoria_id']);
    }

    public function test_empate_vai_para_o_mais_comprado()
    {
        $integral = Produto::create(['nome' => 'Pão integral', 'categoria_id' => $this->mercearia->id, 'unidade' => 'unid']);
        $frances = Produto::create(['nome' => 'Pão francês', 'categoria_id' => $this->mercearia->id, 'unidade' => 'kg']);
        $compra = Compra::create(['data' => now(), 'pago_por_id' => $this->bruno->id, 'criado_por_id' => $this->bruno->id]);
        foreach ([1, 2] as $_) {
            ItemCompra::create(['compra_id' => $compra->id, 'produto_id' => $frances->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 5]);
        }

        $this->assertSame($frances->id, $this->casar('PAO')['produto_id']);
        $this->assertNotSame($integral->id, $this->casar('PAO')['produto_id']);
    }

    public function test_alias_aprendido_casa_certo_e_pode_ser_corrigido()
    {
        $casador = new CasadorProdutos;
        $casador->aprender('SALS HOT DOG SADIA 500G', $this->p['Salsicha']->id);
        $casador->aprender('Salsicha', $this->p['Salsicha']->id); // igual ao nome: não guarda

        $this->assertSame(['sals hot dog sadia 500g'], ProdutoAlias::pluck('alias')->all());
        $r = $this->casar('Sals Hot Dog Sadia 500g');
        $this->assertSame($this->p['Salsicha']->id, $r['produto_id']);
        $this->assertTrue($r['certo']);

        $casador->aprender('SALS HOT DOG SADIA 500G', $this->p['Leite']->id);
        $this->assertSame($this->p['Leite']->id, ProdutoAlias::first()->produto_id);
        $this->assertSame(1, ProdutoAlias::count());
    }

    private function envio(array $itens): Envio
    {
        return Envio::create([
            'tipo' => 'foto',
            'status' => Envio::AGUARDANDO_REVISAO,
            'enviado_por_id' => $this->bruno->id,
            'pago_por_id' => $this->bruno->id,
            'dados_extraidos' => ['fonte' => 'claude', 'data' => now()->toDateString(), 'local' => 'Mercado', 'itens' => $itens],
        ]);
    }

    public function test_revisao_traz_sugestao_texto_original_e_categoria()
    {
        $envio = $this->envio([
            ['descricao' => 'Arroz', 'quantidade' => 1, 'unidade' => 'kg', 'preco_total' => 25],
            ['descricao' => 'SALS HOT DOG SADIA 500G', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 12],
            ['descricao' => 'DETERGENTE YPE 500ML', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 3, 'categoria' => 'Mercearia'],
            ['descricao' => 'DOCE DE ABOBORA CASEIRO', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 2],
        ]);

        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $envio->id]))
            ->assertInertia(fn (Assert $p) => $p
                ->where('inicial.itens.0.produto_id', $this->p['Arroz']->id)
                ->where('inicial.itens.0.sugerido', false)
                ->where('inicial.itens.1.produto_id', $this->p['Salsicha']->id)
                ->where('inicial.itens.1.sugerido', true)
                ->where('inicial.itens.1.descricao_original', 'SALS HOT DOG SADIA 500G')
                // Produto novo com a categoria que o Claude sugeriu e o nome sem caixa alta.
                ->where('inicial.itens.2.produto_id', null)
                ->where('inicial.itens.2.novo_produto.nome', 'Detergente ype 500ml')
                ->where('inicial.itens.2.novo_produto.categoria_id', $this->mercearia->id)
                // Sem categoria do Claude (ex.: SEFAZ): a do produto mais parecido, mesmo abaixo do limite.
                ->where('inicial.itens.3.produto_id', null)
                ->where('inicial.itens.3.novo_produto.categoria_id', $this->mercearia->id));
    }

    public function test_confirmar_revisao_aprende_os_nomes_da_nota()
    {
        $envio = $this->envio([['descricao' => 'SALS HOT DOG SADIA 500G', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 12]]);
        $item = fn (array $extra) => array_merge(['quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 10, 'divisao' => 'repartido'], $extra);

        $this->actingAs($this->bruno)->post(route('compras.store'), [
            'data' => now()->toDateString(),
            'local_nome' => 'Mercado',
            'pago_por_id' => $this->bruno->id,
            'divisao_padrao' => 'repartido',
            'envio_id' => $envio->id,
            'itens' => [
                $item(['produto_id' => $this->p['Salsicha']->id, 'descricao_original' => 'SALS HOT DOG SADIA 500G']),
                $item(['novo_produto' => ['nome' => 'Detergente', 'categoria_id' => $this->mercearia->id, 'unidade' => 'unid'], 'descricao_original' => 'DETERG YPE NEUTRO 500ML']),
                $item(['produto_id' => $this->p['Arroz']->id]), // digitado à mão: nada a aprender
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $detergente = Produto::where('nome', 'Detergente')->firstOrFail();
        $this->assertSame([
            'deterg ype neutro 500ml' => $detergente->id,
            'sals hot dog sadia 500g' => $this->p['Salsicha']->id,
        ], ProdutoAlias::orderBy('alias')->pluck('produto_id', 'alias')->all());

        // Na próxima nota, o mesmo texto já casa certo.
        $r = $this->casar('DETERG YPE NEUTRO 500ML');
        $this->assertSame($detergente->id, $r['produto_id']);
        $this->assertTrue($r['certo']);
    }

    public function test_esquema_do_claude_oferece_as_categorias()
    {
        $esquema = DadosLidos::esquema(DadosLidos::categorias());
        $categoria = $esquema['properties']['itens']['items']['properties']['categoria'];

        $this->assertSame(['Frios e laticínios', 'Hortifrúti', 'Mercearia', null], $categoria['enum']);
        $this->assertContains('categoria', $esquema['properties']['itens']['items']['required']);

        $dados = DadosLidos::validar(['itens' => [['descricao' => 'Leite', 'quantidade' => 1, 'unidade' => 'l', 'preco_total' => 5, 'categoria' => 'Frios e laticínios']]], 'nesta foto');
        $this->assertSame('Frios e laticínios', $dados['itens'][0]['categoria']);
    }
}
