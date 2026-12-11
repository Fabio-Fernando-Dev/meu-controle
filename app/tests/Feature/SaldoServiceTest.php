<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Produto;
use App\Models\Reembolso;
use App\Models\Transferencia;
use App\Models\User;
use App\Services\SaldoService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SaldoServiceTest extends TestCase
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

    /** Compra com itens [valor, dono_id|null, juros?, congelada?]. */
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
                'dono_id' => $i[1], 'juros' => $i[2] ?? 0, 'divisao_congelada' => $i[3] ?? null,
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

    private function saldo(?string $ate = null): array
    {
        return app(SaldoService::class)->calcular($this->bruno, $this->ana, $ate ? CarbonImmutable::parse($ate) : null);
    }

    public function test_divisoes_dos_itens()
    {
        $this->compra($this->bruno, '2026-03-01', [
            [100, null],               // repartido: Ana deve 50
            [30, $this->ana->id],    // todo da Ana: deve 30
            [40, $this->bruno->id],    // todo do Bruno: nada
            [10, null, 0, [$this->ana->id => 3, $this->bruno->id => 7]], // ponderado: Ana deve 3
        ]);
        $this->compra($this->ana, '2026-03-02', [[20, null]]); // Bruno deve 10

        $this->assertSame(['b_deve_a' => 83.0, 'a_deve_b' => 10.0, 'saldo' => 73.0], $this->saldo());
    }

    public function test_compra_parcelada_conta_parcela_a_parcela_com_juros()
    {
        // 4 parcelas: itens 100 + juros 20 = 120, repartido → Ana deve 60 no fim, 15 por mês
        $this->compra($this->bruno, '2026-01-10', [[100, null, 20]], parcelas: 4);

        $this->assertEqualsWithDelta(15, $this->saldo('2026-01-31')['saldo'], 0.001);
        $this->assertEqualsWithDelta(30, $this->saldo('2026-02-15')['saldo'], 0.001);
        $this->assertEqualsWithDelta(60, $this->saldo('2026-12-31')['saldo'], 0.001);
    }

    public function test_data_limite_e_compra_nao_confirmada()
    {
        $this->compra($this->bruno, '2026-05-01', [[100, null]]);
        $this->compra($this->bruno, '2026-05-02', [[500, null]], status: 'aguardando_revisao');

        $this->assertSame(0.0, $this->saldo('2026-04-30')['saldo']);
        $this->assertSame(50.0, $this->saldo('2026-05-31')['saldo']);
    }

    public function test_transferencias_e_reembolsos()
    {
        $this->compra($this->bruno, '2026-06-01', [[200, null]]); // Ana deve 100
        Transferencia::create(['data' => '2026-06-05', 'de_id' => $this->ana->id, 'para_id' => $this->bruno->id, 'valor' => 60]);
        // Bruno recebeu 40 de reembolso repartido: metade (20) era da Ana
        Reembolso::create(['data' => '2026-06-06', 'de_quem' => 'Loja', 'recebido_por_id' => $this->bruno->id, 'dono_id' => null, 'valor' => 40]);
        // reembolso todo do Bruno, recebido por ele: não mexe no saldo
        Reembolso::create(['data' => '2026-06-07', 'de_quem' => 'Tia', 'recebido_por_id' => $this->bruno->id, 'dono_id' => $this->bruno->id, 'valor' => 99]);
        // Ana recebeu 10 que eram todos do Bruno: ela passa a dever 10
        Reembolso::create(['data' => '2026-06-08', 'de_quem' => 'Amigo', 'recebido_por_id' => $this->ana->id, 'dono_id' => $this->bruno->id, 'valor' => 10]);

        // Ana: 100 − 20 (reembolso) = 80; Bruno: 60 (transferência) − 10 (reembolso que a Ana recebeu)
        $s = $this->saldo();
        $this->assertEqualsWithDelta(80, $s['b_deve_a'], 0.001);
        $this->assertEqualsWithDelta(50, $s['a_deve_b'], 0.001);
        $this->assertEqualsWithDelta(30, $s['saldo'], 0.001);
    }

    public function test_historico_mes_a_mes_bate_com_o_saldo()
    {
        $this->compra($this->bruno, '2026-01-10', [[100, null, 20]], parcelas: 4); // Ana deve 15/mês, jan–abr
        $this->compra($this->ana, '2026-02-05', [[40, null]]);                   // Bruno deve 20 em fev
        Transferencia::create(['data' => '2026-03-20', 'de_id' => $this->ana->id, 'para_id' => $this->bruno->id, 'valor' => 25]);
        Reembolso::create(['data' => '2026-04-02', 'de_quem' => 'Loja', 'recebido_por_id' => $this->bruno->id, 'dono_id' => null, 'valor' => 10]);
        $this->compra($this->bruno, '2026-05-01', [[1000, null]], status: 'aguardando_revisao'); // não conta

        $h = app(SaldoService::class)->historico($this->bruno, $this->ana, CarbonImmutable::parse('2026-05-15'));

        // Saldo > 0: Ana deve ao Bruno. jan 15; fev 15+15−20=10; mar 10+15−25=0; abr 0+15−5=10; mai 10.
        $this->assertSame([
            ['mes' => '2026-01', 'saldo' => 15.0, 'transferido' => 0.0],
            ['mes' => '2026-02', 'saldo' => 10.0, 'transferido' => 0.0],
            ['mes' => '2026-03', 'saldo' => 0.0, 'transferido' => 25.0],
            ['mes' => '2026-04', 'saldo' => 10.0, 'transferido' => 0.0],
            ['mes' => '2026-05', 'saldo' => 10.0, 'transferido' => 0.0],
        ], $h['pontos']);
        $this->assertSame([['data' => '2026-03-20', 'de' => 'Ana', 'para' => 'Bruno', 'valor' => 25.0]], $h['transferencias']);

        foreach ($h['pontos'] as $p) {
            $fim = min(CarbonImmutable::parse($p['mes'].'-01')->endOfMonth()->toDateString(), '2026-05-15');
            $this->assertEqualsWithDelta($this->saldo($fim)['saldo'], $p['saldo'], 0.001, $p['mes']);
        }
    }

    public function test_historico_sem_lancamentos_e_parcela_futura()
    {
        $this->assertSame(['pontos' => [], 'transferencias' => []], app(SaldoService::class)->historico($this->bruno, $this->ana));

        // Parcelas futuras não entram no histórico: o último ponto é o saldo de hoje.
        $this->compra($this->bruno, now()->subMonth()->toDateString(), [[300, null]], parcelas: 3);
        $h = app(SaldoService::class)->historico($this->bruno, $this->ana);
        $this->assertSame($this->saldo()['saldo'], end($h['pontos'])['saldo']);
        $this->assertSame(100.0, end($h['pontos'])['saldo']);
    }

    public function test_tela_mostra_o_mesmo_saldo_para_os_dois()
    {
        $this->compra($this->bruno, now()->toDateString(), [[50, null], [70, $this->bruno->id]]);

        foreach ([$this->bruno, $this->ana] as $quem) {
            $this->actingAs($quem)->get(route('analises'))->assertOk()
                ->assertInertia(fn (Assert $p) => $p
                    ->where('saldo.a', 'Bruno')->where('saldo.b', 'Ana')
                    ->where('saldo.pontos.0.saldo', 25));
        }
    }
}
