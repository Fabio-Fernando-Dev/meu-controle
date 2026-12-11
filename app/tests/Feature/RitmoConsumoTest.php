<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Local;
use App\Models\Produto;
use App\Models\User;
use App\Services\RitmoConsumo;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RitmoConsumoTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    private int $categoria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana']);
        $this->categoria = Categoria::create(['nome' => 'Outros'])->id;
    }

    private function produto(string $nome, bool $acompanhado = true): int
    {
        return Produto::create(['nome' => $nome, 'categoria_id' => $this->categoria, 'unidade' => 'kg', 'acompanhado' => $acompanhado])->id;
    }

    private function comprar(int $produto, string $data, float $quant, User $pagou, ?int $dono = null, ?int $local = null): void
    {
        $c = Compra::create(['data' => $data, 'pago_por_id' => $pagou->id, 'status' => 'confirmada', 'origem' => 'manual', 'local_id' => $local]);
        $c->itens()->create(['produto_id' => $produto, 'quant_embalagem' => $quant, 'num_embalagens' => 1, 'preco_embalagem' => 10, 'dono_id' => $dono]);
    }

    private function ritmo(User $user, string $hoje = '2026-06-15'): array
    {
        return collect(app(RitmoConsumo::class)->calcular($user, CarbonImmutable::parse($hoje)))->keyBy('nome')->all();
    }

    public function test_intervalo_quantidade_e_proxima_compra()
    {
        $arroz = $this->produto('Arroz');
        $mercado = Local::create(['nome' => 'Mercado'])->id;
        $this->comprar($arroz, '2026-05-01', 2, $this->bruno, local: $mercado);
        $this->comprar($arroz, '2026-05-11', 1, $this->ana);
        $this->comprar($arroz, '2026-05-11', 1, $this->bruno); // mesmo dia: soma 2
        $this->comprar($arroz, '2026-05-21', 2, $this->bruno);

        $r = $this->ritmo($this->bruno)['Arroz'];

        $this->assertSame(10.0, $r['intervalo_dias']);
        $this->assertSame(6.0, $r['por_mes']); // 2 kg a cada 10 dias
        $this->assertSame('2026-05-21', $r['ultima']);
        $this->assertSame('2026-05-31', $r['proxima']);
        $this->assertSame(-15, $r['dias_para_proxima']);
        $this->assertTrue($r['parado']); // 25 dias sem comprar > 2 × 10
        $this->assertFalse($this->ritmo($this->bruno, '2026-06-10')['Arroz']['parado']); // 20 dias: ainda não
        $this->assertSame([
            ['data' => '2026-05-21', 'quantidade' => 2.0, 'local' => 'Sem local'],
            ['data' => '2026-05-11', 'quantidade' => 2.0, 'local' => 'Sem local'],
            ['data' => '2026-05-01', 'quantidade' => 2.0, 'local' => 'Mercado'],
        ], $r['compras']);
    }

    public function test_usa_so_as_ultimas_compras_e_ignora_futuro()
    {
        $cafe = $this->produto('Café');
        // Antigo: a cada 60 dias; recente (7 dias de compra): a cada 7 dias.
        $this->comprar($cafe, '2025-10-01', 1, $this->bruno);
        $this->comprar($cafe, '2025-12-01', 1, $this->bruno);
        for ($n = 0; $n < 7; $n++) {
            $this->comprar($cafe, CarbonImmutable::parse('2026-05-01')->addDays(7 * $n)->toDateString(), 1, $this->bruno);
        }
        $this->comprar($cafe, '2026-07-01', 1, $this->bruno); // depois de "hoje"

        $r = $this->ritmo($this->bruno)['Café'];
        $this->assertSame(7.0, $r['intervalo_dias']);
        $this->assertCount(7, $r['compras']);
        $this->assertSame('2026-06-12', $r['ultima']);
        $this->assertSame(4, $r['dias_para_proxima']);
        $this->assertFalse($r['parado']);
    }

    public function test_insuficiente_nao_acompanhado_visibilidade_e_ordem()
    {
        $feijao = $this->produto('Feijão');
        $this->comprar($feijao, '2026-06-01', 1, $this->bruno);
        $this->comprar($this->produto('Sabão', false), '2026-06-01', 1, $this->bruno);
        $vinho = $this->produto('Vinho');
        $this->comprar($vinho, '2026-06-01', 1, $this->bruno, $this->bruno->id); // pessoal do Bruno
        $this->comprar($vinho, '2026-06-05', 1, $this->bruno, $this->bruno->id);
        $leite = $this->produto('Leite');
        $this->comprar($leite, '2026-06-10', 1, $this->ana);
        $this->comprar($leite, '2026-06-12', 1, $this->ana);

        $bruno = app(RitmoConsumo::class)->calcular($this->bruno, CarbonImmutable::parse('2026-06-15'));
        // Leite com ritmo; Feijão sem ritmo; Vinho parado (10 dias sem comprar > 2 × 4) no fim; Sabão não é acompanhado.
        $this->assertSame(['Leite', 'Feijão', 'Vinho'], array_column($bruno, 'nome'));
        $this->assertSame([false, false, true], array_column($bruno, 'parado'));
        $this->assertNull($bruno[1]['intervalo_dias']);
        $this->assertNull($bruno[1]['proxima']);

        $this->assertSame(['Leite', 'Feijão'], array_keys($this->ritmo($this->ana)));
    }

    public function test_tela_traz_o_ritmo()
    {
        $arroz = $this->produto('Arroz');
        $this->comprar($arroz, '2026-05-01', 1, $this->bruno);

        $this->actingAs($this->bruno)->get(route('analises'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('ritmo', 1)->where('ritmo.0.nome', 'Arroz'));
    }
}
