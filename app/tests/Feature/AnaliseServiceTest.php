<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Local;
use App\Models\Produto;
use App\Models\User;
use App\Services\AnaliseService;
use App\Services\FiltroAnalise;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AnaliseServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    private int $produto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->produto = Produto::create(['nome' => 'Coisa', 'categoria_id' => Categoria::create(['nome' => 'Outros'])->id, 'unidade' => 'unid'])->id;
    }

    /** Compra com itens [valor, dono_id|null, juros?, desconto?]. */
    private function compra(User $pagou, string $data, array $itens, ?int $parcelas = null, string $status = 'confirmada'): Compra
    {
        $compra = Compra::create([
            'data' => $data, 'pago_por_id' => $pagou->id, 'status' => $status, 'origem' => 'manual',
            'parcelas_total' => $parcelas,
            'valor_total_parcelado' => $parcelas ? array_sum(array_map(fn ($i) => $i[0] + ($i[2] ?? 0), $itens)) : null,
        ]);
        foreach ($itens as $i) {
            $compra->itens()->create([
                'produto_id' => $this->produto, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => $i[0],
                'dono_id' => $i[1], 'juros' => $i[2] ?? 0, 'desconto' => $i[3] ?? 0,
            ]);
        }
        if ($parcelas) {
            $total = (float) $compra->valor_total_parcelado;
            for ($n = 1; $n <= $parcelas; $n++) {
                $compra->parcelas()->create(['numero' => $n, 'vencimento' => CarbonImmutable::parse($data)->addMonths($n - 1), 'valor' => $total / $parcelas]);
            }
        }

        return $compra;
    }

    private function total(User $user, array $filtro = []): float
    {
        $f = new FiltroAnalise(
            CarbonImmutable::parse($filtro['inicio'] ?? '2026-01-01'),
            CarbonImmutable::parse($filtro['fim'] ?? '2026-12-31'),
            $filtro['visao'] ?? FiltroAnalise::MINHA_PARTE,
            $filtro['data'] ?? FiltroAnalise::DATA_COMPRA,
            $filtro['escopo'] ?? FiltroAnalise::TUDO,
        );

        return round(app(AnaliseService::class)->linhas($user, $f)->sum('valor'), 2);
    }

    public function test_minha_parte_e_o_que_eu_paguei()
    {
        // Bruno pagou: 100 repartido, 30 da Ana, 40 do Bruno.
        $this->compra($this->bruno, '2026-03-01', [[100, null], [30, $this->ana->id], [40, $this->bruno->id]]);
        // Ana pagou: 20 repartido.
        $this->compra($this->ana, '2026-03-02', [[20, null]]);

        // Bruno: 50 + 40 + 10 = 100 (minha parte); pagou 170.
        $this->assertSame(100.0, $this->total($this->bruno));
        $this->assertSame(170.0, $this->total($this->bruno, ['visao' => FiltroAnalise::PAGUEI]));
        // Ana: 50 + 30 + 10 = 90; pagou 20.
        $this->assertSame(90.0, $this->total($this->ana));
        $this->assertSame(20.0, $this->total($this->ana, ['visao' => FiltroAnalise::PAGUEI]));
    }

    public function test_itens_pessoais_do_outro_nunca_entram()
    {
        // Compra mista do Bruno: 100 repartido + 999 pessoal dele. Gasto pessoal puro dele: 500.
        $this->compra($this->bruno, '2026-04-01', [[100, null], [999, $this->bruno->id]]);
        $this->compra($this->bruno, '2026-04-02', [[500, $this->bruno->id]]);

        $linhas = app(AnaliseService::class)->linhas($this->ana, new FiltroAnalise(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31')));
        $this->assertCount(1, $linhas);
        $this->assertSame(50.0, $linhas->first()['valor']);
        $this->assertSame(0.0, $this->total($this->ana, ['escopo' => FiltroAnalise::PESSOAL]));

        // Para o Bruno: casa = 50; pessoal = 999 + 500.
        $this->assertSame(50.0, $this->total($this->bruno, ['escopo' => FiltroAnalise::CASA]));
        $this->assertSame(1499.0, $this->total($this->bruno, ['escopo' => FiltroAnalise::PESSOAL]));
    }

    public function test_data_da_compra_e_mes_da_parcela_com_juros()
    {
        // Dez/2025, 4 parcelas: 100 + 20 de juros = 120 repartido → minha parte 60, 15 por parcela (dez, jan, fev, mar).
        $this->compra($this->bruno, '2025-12-10', [[100, null, 20]], parcelas: 4);

        $this->assertSame(0.0, $this->total($this->bruno));
        $this->assertSame(60.0, $this->total($this->bruno, ['inicio' => '2025-12-01']));
        $this->assertSame(45.0, $this->total($this->bruno, ['data' => FiltroAnalise::DATA_PARCELA]));
        $this->assertSame(15.0, $this->total($this->bruno, ['data' => FiltroAnalise::DATA_PARCELA, 'inicio' => '2026-02-01', 'fim' => '2026-02-28']));

        $meses = app(AnaliseService::class)
            ->linhas($this->bruno, new FiltroAnalise(CarbonImmutable::parse('2025-01-01'), CarbonImmutable::parse('2026-12-31'), data: FiltroAnalise::DATA_PARCELA))
            ->pluck('mes')->all();
        $this->assertSame(['2025-12', '2026-01', '2026-02', '2026-03'], $meses);
    }

    public function test_desconto_preco_zero_e_compra_nao_confirmada()
    {
        $this->compra($this->bruno, '2026-05-01', [[100, null, 0, 10], [0, null]]); // desconto 10; brinde
        $this->compra($this->bruno, '2026-05-02', [[500, null]], status: 'aguardando_revisao');

        $linhas = app(AnaliseService::class)->linhas($this->bruno, new FiltroAnalise(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31')));
        $this->assertCount(1, $linhas);
        $this->assertSame(45.0, $linhas->first()['valor']);
    }

    public function test_filtros_da_url_invalidos_voltam_ao_padrao()
    {
        $f = FiltroAnalise::deRequest(Request::create('/', 'GET', ['inicio' => 'xyz', 'fim' => '2026-13', 'visao' => 'outra', 'data' => 'parcela', 'escopo' => 'casa']));

        $this->assertSame(FiltroAnalise::MINHA_PARTE, $f->visao);
        $this->assertSame(FiltroAnalise::DATA_PARCELA, $f->data);
        $this->assertSame(FiltroAnalise::CASA, $f->escopo);
        $this->assertSame(now()->subMonths(11)->startOfMonth()->toDateString(), $f->inicio->toDateString());
        $this->assertSame(now()->toDateString(), $f->fim->toDateString());
    }

    public function test_periodo_em_meses_e_invertido()
    {
        $f = FiltroAnalise::deRequest(Request::create('/', 'GET', ['inicio' => '2026-05', 'fim' => '2026-02']));

        $this->assertSame('2026-02-01', $f->inicio->toDateString());
        $this->assertSame('2026-05-31', $f->fim->toDateString());
        $this->assertSame(['inicio' => '2026-02', 'fim' => '2026-05'], array_slice($f->paraArray(), 0, 2));
    }

    public function test_tela_analises()
    {
        $this->get(route('analises'))->assertRedirect(route('login'));

        $this->compra($this->bruno, '2026-04-01', [[100, null], [999, $this->bruno->id]]);
        $this->compra($this->bruno, '2026-04-02', [[500, $this->bruno->id]]);
        $query = ['inicio' => '2026-01', 'fim' => '2026-12'];

        $this->actingAs($this->bruno)->get(route('analises', $query))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Analises')
                ->where('filtro', ['inicio' => '2026-01', 'fim' => '2026-12', 'visao' => 'minha_parte', 'data' => 'compra', 'escopo' => 'tudo'])
                ->where('resumo.total', 1549)
                ->where('resumo.compras', 2)
                ->where('resumo.meses', 1));

        // A Ana vê só a metade dela do item repartido.
        $this->actingAs($this->ana)->get(route('analises', $query))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('resumo.total', 50)->where('resumo.compras', 1));
    }

    public function test_gastos_por_mes_categoria_local_e_divisao()
    {
        $mercado = Local::create(['nome' => 'Mercado'])->id;
        $limpeza = Produto::create(['nome' => 'Sabão', 'categoria_id' => Categoria::create(['nome' => 'Limpeza'])->id, 'unidade' => 'unid'])->id;

        $c1 = $this->compra($this->bruno, '2026-02-10', [[100, null], [40, $this->bruno->id]]); // casa 50, pessoal 40
        $c1->update(['local_id' => $mercado]);
        $c1->itens()->first()->update(['produto_id' => $limpeza]);
        $this->compra($this->ana, '2026-04-05', [[60, null]]); // casa 30, sem local

        $f = new FiltroAnalise(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-04-30'));
        $servico = app(AnaliseService::class);
        $g = $servico->gastos($servico->linhas($this->bruno, $f), $f);

        $this->assertSame([
            ['mes' => '2026-01', 'casa' => 0.0, 'pessoal' => 0.0],
            ['mes' => '2026-02', 'casa' => 50.0, 'pessoal' => 40.0],
            ['mes' => '2026-03', 'casa' => 0.0, 'pessoal' => 0.0],
            ['mes' => '2026-04', 'casa' => 30.0, 'pessoal' => 0.0],
        ], $g['meses']);
        $this->assertSame([['nome' => 'Limpeza', 'valor' => 50.0], ['nome' => 'Outros', 'valor' => 70.0]], array_reverse($g['categorias']));
        $this->assertSame([['nome' => 'Mercado', 'valor' => 90.0], ['nome' => 'Sem local', 'valor' => 30.0]], $g['locais']);
        $this->assertSame([['nome' => 'Repartido', 'valor' => 80.0], ['nome' => 'Bruno', 'valor' => 40.0]], $g['divisoes']);
    }

    public function test_ranking_junta_o_que_passa_de_dez()
    {
        for ($n = 1; $n <= 12; $n++) {
            $this->compra($this->bruno, '2026-03-01', [[$n * 10, $this->bruno->id]])
                ->update(['local_id' => Local::create(['nome' => "Loja $n"])->id]);
        }

        $f = new FiltroAnalise(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
        $servico = app(AnaliseService::class);
        $locais = $servico->gastos($servico->linhas($this->bruno, $f), $f)['locais'];

        $this->assertCount(11, $locais);
        $this->assertSame(['nome' => 'Loja 12', 'valor' => 120.0], $locais[0]);
        $this->assertSame(['nome' => 'Demais locais', 'valor' => 30.0], $locais[10]); // lojas 1 e 2
    }

    public function test_historico_de_preco_e_comparacao_entre_mercados()
    {
        $barato = Local::create(['nome' => 'Barato'])->id;
        $caro = Local::create(['nome' => 'Caro'])->id;
        $arroz = Produto::create(['nome' => 'Arroz', 'categoria_id' => Categoria::first()->id, 'unidade' => 'kg'])->id;

        $item = function (User $pagou, string $data, int $local, float $quant, float $preco, ?int $dono = null, float $desconto = 0, float $juros = 0) use ($arroz) {
            $c = Compra::create(['data' => $data, 'pago_por_id' => $pagou->id, 'status' => 'confirmada', 'origem' => 'manual', 'local_id' => $local]);
            $c->itens()->create(['produto_id' => $arroz, 'quant_embalagem' => $quant, 'num_embalagens' => 1, 'preco_embalagem' => $preco,
                'dono_id' => $dono, 'desconto' => $desconto, 'juros' => $juros]);
        };

        $item($this->bruno, '2026-02-01', $caro, 5, 30);                     // 6,00/kg
        $item($this->ana, '2026-03-01', $barato, 5, 25, desconto: 5);      // 4,00/kg (desconto conta)
        $item($this->bruno, '2026-04-01', $barato, 1, 6, juros: 2);          // 6,00/kg (juros não contam)
        $item($this->bruno, '2026-05-01', $barato, 1, 0);                    // brinde: fora
        $item($this->bruno, '2026-06-01', $caro, 1, 99, $this->bruno->id);   // pessoal do Bruno: Ana não vê

        $f = new FiltroAnalise(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
        $servico = app(AnaliseService::class);

        $ana = $servico->precos($this->ana, $arroz, $f);
        $this->assertSame([6.0, 4.0, 6.0], array_column($ana['pontos'], 'preco'));
        $this->assertSame([
            // Barato: (20 + 6) / 6 kg
            ['local' => 'Barato', 'medio' => 4.33, 'ultimo' => 6.0, 'data_ultimo' => '2026-04-01', 'compras' => 2],
            ['local' => 'Caro', 'medio' => 6.0, 'ultimo' => 6.0, 'data_ultimo' => '2026-02-01', 'compras' => 1],
        ], $ana['mercados']);

        $this->assertCount(4, $servico->precos($this->bruno, $arroz, $f)['pontos']);
        $this->assertSame([], $servico->precos($this->bruno, $arroz, new FiltroAnalise(CarbonImmutable::parse('2025-01-01'), CarbonImmutable::parse('2025-12-31')))['pontos']);
    }

    public function test_tela_so_oferece_produtos_comprados_visiveis()
    {
        $segredo = Produto::create(['nome' => 'Segredo', 'categoria_id' => Categoria::first()->id, 'unidade' => 'unid'])->id;
        $c = $this->compra($this->bruno, '2026-03-01', [[10, $this->bruno->id]]);
        $c->itens()->first()->update(['produto_id' => $segredo]);
        $this->compra($this->bruno, '2026-03-02', [[20, null]]); // "Coisa", da casa
        $query = ['inicio' => '2026-01', 'fim' => '2026-12'];

        $this->actingAs($this->ana)->get(route('analises', $query + ['produto' => $segredo]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('produtos.0.nome', 'Coisa')->has('produtos', 1)
                ->where('preco', null));

        $this->actingAs($this->bruno)->get(route('analises', $query + ['produto' => $segredo]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->has('produtos', 2)
                ->where('preco.produto.nome', 'Segredo')
                ->where('preco.pontos.0.preco', 10)
                ->where('preco.mercados.0.local', 'Sem local'));
    }

    public function test_produtos_que_mais_pesam()
    {
        $leite = Produto::create(['nome' => 'Leite', 'categoria_id' => Categoria::first()->id, 'unidade' => 'l'])->id;
        $c = Compra::create(['data' => '2026-03-01', 'pago_por_id' => $this->bruno->id, 'status' => 'confirmada', 'origem' => 'manual']);
        $c->itens()->create(['produto_id' => $leite, 'quant_embalagem' => 1, 'num_embalagens' => 12, 'preco_embalagem' => 5, 'dono_id' => null]); // 60 → 30
        $this->compra($this->bruno, '2026-03-02', [[20, null]]);              // Coisa: 10
        $this->compra($this->ana, '2026-03-03', [[40, null]]);              // Coisa: 20
        for ($n = 1; $n <= 16; $n++) {
            $p = Produto::create(['nome' => "P$n", 'categoria_id' => Categoria::first()->id, 'unidade' => 'unid'])->id;
            $x = Compra::create(['data' => '2026-03-04', 'pago_por_id' => $this->bruno->id, 'status' => 'confirmada', 'origem' => 'manual']);
            $x->itens()->create(['produto_id' => $p, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 2, 'dono_id' => $this->bruno->id]);
        }

        $f = new FiltroAnalise(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-12-31'));
        $servico = app(AnaliseService::class);
        $produtos = $servico->gastos($servico->linhas($this->bruno, $f), $f)['produtos'];

        // Total: 30 + 30 + 16 × 2 = 92.
        $this->assertCount(15, $produtos);
        $this->assertSame(['nome' => 'Leite', 'unidade' => 'l', 'valor' => 30.0, 'percentual' => 32.6, 'quantidade' => 12.0, 'compras' => 1], $produtos[0]);
        $this->assertSame(['nome' => 'Coisa', 'unidade' => 'unid', 'valor' => 30.0, 'percentual' => 32.6, 'quantidade' => 2.0, 'compras' => 2], $produtos[1]);

        // Na Ana não aparecem os itens pessoais do Bruno.
        $daAna = $servico->gastos($servico->linhas($this->ana, $f), $f)['produtos'];
        $this->assertEqualsCanonicalizing(['Coisa', 'Leite'], array_column($daAna, 'nome'));
    }

    public function test_compromissos_futuros()
    {
        $loja = Local::create(['nome' => 'Loja'])->id;
        // Bruno, 4 × 30 (100 + 20 de juros), repartido; começa em mar/2026.
        $this->compra($this->bruno, '2026-03-10', [[100, null, 20]], parcelas: 4)->update(['local_id' => $loja]);
        // Ana, 2 × 50, todo dela: o Bruno não vê.
        $this->compra($this->ana, '2026-04-01', [[100, $this->ana->id]], parcelas: 2);
        // Bruno, já quitada.
        $this->compra($this->bruno, '2026-01-01', [[60, null]], parcelas: 2);
        // À vista: nunca é compromisso.
        $this->compra($this->bruno, '2026-04-02', [[500, null]]);

        $hoje = CarbonImmutable::parse('2026-04-15');
        $f = new FiltroAnalise(CarbonImmutable::parse('2020-01-01'), CarbonImmutable::parse('2020-12-31')); // período ignorado
        $servico = app(AnaliseService::class);

        $minha = $servico->compromissos($this->bruno, $f, $hoje);
        $this->assertSame([['mes' => '2026-05', 'valor' => 15.0], ['mes' => '2026-06', 'valor' => 15.0]], $minha['meses']);
        $this->assertSame([[
            'id' => 1, 'data' => '2026-03-10', 'local' => 'Loja', 'descricao' => 'Coisa',
            'parcelas' => 4, 'pagas' => 2, 'valor_parcela' => 15.0, 'falta' => 30.0, 'ultima' => '2026-06-10',
        ]], $minha['compras']);

        $paguei = $servico->compromissos($this->bruno, new FiltroAnalise(visao: FiltroAnalise::PAGUEI), $hoje);
        $this->assertSame(60.0, $paguei['compras'][0]['falta']);

        $this->assertSame([], $servico->compromissos($this->bruno, new FiltroAnalise(escopo: FiltroAnalise::PESSOAL), $hoje)['compras']);

        // Ana: a parte dela na compra do Bruno (15/mês) + a compra dela (50 em mai).
        $daAna = $servico->compromissos($this->ana, $f, $hoje);
        $this->assertSame([['mes' => '2026-05', 'valor' => 65.0], ['mes' => '2026-06', 'valor' => 15.0]], $daAna['meses']);
    }
}
