<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Local;
use App\Models\Produto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fase 4, passo 9: nada do gasto pessoal de uma pessoa chega à tela Análises da outra,
 * em nenhuma seção (gastos, ranking, busca e histórico de preço, ritmo, compromissos, saldo).
 */
class AnalisesVisibilidadeTest extends TestCase
{
    use RefreshDatabase;

    public function test_gasto_pessoal_do_outro_nao_aparece_em_nenhuma_secao()
    {
        $bruno = User::factory()->create(['name' => 'Bruno']);
        $ana = User::factory()->create(['name' => 'Ana']);
        $categoria = Categoria::create(['nome' => 'Outros'])->id;
        $comum = Produto::create(['nome' => 'Arroz', 'categoria_id' => $categoria, 'unidade' => 'kg', 'acompanhado' => true])->id;
        $segredo = Produto::create(['nome' => 'Xyzzy Secreto', 'categoria_id' => Categoria::create(['nome' => 'Categoria Xyzzy'])->id,
            'unidade' => 'unid', 'acompanhado' => true])->id;
        $loja = Local::create(['nome' => 'Loja Xyzzy'])->id;

        $comprar = function (string $data, array $itens, ?int $local = null, ?int $parcelas = null) use ($bruno) {
            $total = array_sum(array_column($itens, 1));
            $c = Compra::create(['data' => $data, 'pago_por_id' => $bruno->id, 'status' => 'confirmada', 'origem' => 'manual',
                'local_id' => $local, 'parcelas_total' => $parcelas, 'valor_total_parcelado' => $parcelas ? $total : null]);
            foreach ($itens as [$produto, $preco, $dono]) {
                $c->itens()->create(['produto_id' => $produto, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => $preco, 'dono_id' => $dono]);
            }
            for ($n = 1; $n <= ($parcelas ?? 0); $n++) {
                $c->parcelas()->create(['numero' => $n, 'vencimento' => now()->parse($data)->addMonths($n - 1), 'valor' => $total / $parcelas]);
            }
        };

        $hoje = now();
        // Gasto pessoal do Bruno, parcelado, numa loja só dele, várias vezes (ritmo).
        foreach ([3, 2, 1] as $meses) {
            $comprar($hoje->copy()->subMonths($meses)->toDateString(), [[$segredo, 777.77, $bruno->id]], $loja, 6);
        }
        // Compra mista: item da casa + item pessoal do Bruno.
        $comprar($hoje->copy()->subDays(5)->toDateString(), [[$comum, 40, null], [$segredo, 555.55, $bruno->id]]);
        $comprar($hoje->copy()->subDays(2)->toDateString(), [[$comum, 20, null]]);

        $query = ['inicio' => $hoje->copy()->subMonths(11)->format('Y-m'), 'fim' => $hoje->format('Y-m')];
        $proibidos = ['Xyzzy', '777', '555'];

        foreach (['minha_parte', 'paguei'] as $visao) {
            foreach (['tudo', 'casa', 'pessoal'] as $escopo) {
                foreach (['compra', 'parcela'] as $data) {
                    $resposta = $this->actingAs($ana)
                        ->get(route('analises', $query + compact('visao', 'escopo', 'data') + ['produto' => $segredo]))
                        ->assertOk();
                    $conteudo = json_encode($resposta->inertiaProps(), JSON_UNESCAPED_UNICODE);
                    foreach ($proibidos as $texto) {
                        $this->assertStringNotContainsString($texto, $conteudo, "$visao/$escopo/$data");
                    }
                }
            }
        }

        // Controle: o próprio Bruno vê o gasto dele.
        $doBruno = json_encode($this->actingAs($bruno)->get(route('analises', $query + ['produto' => $segredo]))->inertiaProps(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Xyzzy Secreto', $doBruno);
        $this->assertStringContainsString('Loja Xyzzy', $doBruno);
    }
}
