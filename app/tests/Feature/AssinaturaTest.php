<?php

namespace Tests\Feature;

use App\Models\Assinatura;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\Local;
use App\Models\Produto;
use App\Models\User;
use App\Services\GeradorAssinaturas;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AssinaturaTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    private Produto $drive;

    private Categoria $contas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana', 'usuario' => 'ana']);
        $this->contas = Categoria::create(['nome' => 'Contas']);
        $this->drive = Produto::create(['nome' => 'Google Drive', 'categoria_id' => $this->contas->id, 'unidade' => 'unid']);
    }

    private function assinatura(array $extra = []): Assinatura
    {
        return Assinatura::create(array_merge([
            'produto_id' => $this->drive->id,
            'local_id' => Local::firstOrCreate(['nome' => 'Google'])->id,
            'pago_por_id' => $this->bruno->id,
            'dono_id' => null,
            'valor' => 9.99,
            'dia_mes' => 10,
            'inicio' => '2026-01-10',
            'ultimo_lancamento' => null,
        ], $extra));
    }

    private function datas(Assinatura $a, string $hoje): array
    {
        return array_map(fn (CarbonImmutable $d) => $d->toDateString(), GeradorAssinaturas::datasPendentes($a->fresh(), CarbonImmutable::parse($hoje)));
    }

    public function test_gera_no_dia_e_nao_antes()
    {
        $a = $this->assinatura(['ultimo_lancamento' => '2026-11-10']);

        $this->assertSame([], $this->datas($a, '2026-12-09'));
        $this->assertSame(['2026-12-10'], $this->datas($a, '2026-12-10'));
    }

    public function test_meses_atrasados_limite_e_sem_ultimo_lancamento()
    {
        $this->assertSame(['2026-10-10', '2026-11-10', '2026-12-10'], $this->datas($this->assinatura(['ultimo_lancamento' => '2026-09-10']), '2026-12-15'));

        $velha = $this->assinatura(['inicio' => '2020-01-10', 'ultimo_lancamento' => '2020-05-10']);
        $datas = $this->datas($velha, '2026-12-15');
        $this->assertCount(12, $datas);
        $this->assertSame('2026-01-10', $datas[0]);

        // Sem último lançamento: só o mês atual.
        $this->assertSame(['2026-12-10'], $this->datas($this->assinatura(['inicio' => '2025-03-10']), '2026-12-15'));
        // Nunca antes do início.
        $this->assertSame([], $this->datas($this->assinatura(['inicio' => '2026-12-20', 'dia_mes' => 5]), '2026-12-25'));
    }

    public function test_dia_31_vai_para_o_ultimo_dia_do_mes()
    {
        $a = $this->assinatura(['dia_mes' => 31, 'inicio' => '2026-01-31', 'ultimo_lancamento' => '2026-01-31']);

        $this->assertSame(['2026-02-28', '2026-03-31'], $this->datas($a, '2026-03-31'));
    }

    public function test_gerar_cria_envio_para_revisar_e_nao_duplica()
    {
        $this->travelTo('2026-12-15 10:00');
        $a = $this->assinatura(['ultimo_lancamento' => '2026-11-10', 'dono_id' => $this->ana->id]);
        $this->assinatura(['ativa' => false, 'ultimo_lancamento' => '2026-10-10']); // encerrada

        $this->artisan('assinaturas:gerar')->expectsOutputToContain('1 lançamento')->assertSuccessful();
        $this->actingAs($this->bruno)->get(route('dashboard'))->assertOk(); // painel também gera, sem duplicar

        $envio = Envio::sole();
        $this->assertSame('assinatura', $envio->tipo);
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status);
        $this->assertSame($this->bruno->id, $envio->enviado_por_id);
        $this->assertSame($this->ana->id, $envio->dono_padrao_id);
        $this->assertSame('2026-12-10', $envio->dados_extraidos['data']);
        $this->assertSame('2026-12-10', $a->fresh()->ultimo_lancamento->toDateString());

        // Descartar pula o mês: não volta.
        $this->actingAs($this->bruno)->delete(route('envios.destroy', $envio))->assertRedirect();
        $this->artisan('assinaturas:gerar')->expectsOutputToContain('Nenhum')->assertSuccessful();
    }

    public function test_revisar_e_confirmar_cria_compra_de_assinatura()
    {
        $this->travelTo('2026-12-15 10:00');
        $this->assinatura(['ultimo_lancamento' => '2026-11-10']);
        app(GeradorAssinaturas::class)->gerar();
        $envio = Envio::sole();

        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $envio->id]))
            ->assertInertia(fn (Assert $p) => $p
                ->where('envio.tipo', 'assinatura')
                ->where('inicial.data', '2026-12-10')
                ->where('inicial.local_nome', 'Google')
                ->where('inicial.divisao_padrao', 'repartido')
                ->where('inicial.itens.0.produto_id', $this->drive->id)
                ->where('inicial.itens.0.sugerido', false)
                ->where('inicial.itens.0.preco_embalagem', 9.99));

        $this->actingAs($this->bruno)->post(route('compras.store'), [
            'data' => '2026-12-10',
            'local_nome' => 'Google',
            'pago_por_id' => $this->bruno->id,
            'divisao_padrao' => 'repartido',
            'envio_id' => $envio->id,
            'itens' => [['produto_id' => $this->drive->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 10.49, 'divisao' => 'repartido', 'descricao_original' => 'Google Drive']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $compra = Compra::sole();
        $this->assertSame('assinatura', $compra->origem);
        $this->assertSame(Envio::CONCLUIDO, $envio->fresh()->status);
    }

    public function test_assinatura_pessoal_so_aparece_para_o_dono()
    {
        $this->assinatura(); // da casa
        $pessoal = $this->assinatura(['dono_id' => $this->bruno->id]);

        $this->actingAs($this->bruno)->get(route('assinaturas.index'))
            ->assertInertia(fn (Assert $p) => $p->component('assinaturas/Index')->has('assinaturas', 2));
        $this->actingAs($this->ana)->get(route('assinaturas.index'))
            ->assertInertia(fn (Assert $p) => $p->has('assinaturas', 1));
        $this->actingAs($this->ana)->post(route('assinaturas.alternar', $pessoal))->assertNotFound();
    }

    public function test_criar_com_produto_novo_editar_e_encerrar()
    {
        $dados = [
            'novo_produto' => ['nome' => 'ChatGPT', 'categoria_id' => $this->contas->id],
            'local_nome' => 'OpenAI',
            'pago_por_id' => $this->bruno->id,
            'divisao' => (string) $this->bruno->id,
            'valor' => 110,
            'dia_mes' => 5,
            'inicio' => '2026-12-05',
        ];
        $this->actingAs($this->bruno)->post(route('assinaturas.store'), $dados)->assertSessionHasNoErrors()->assertRedirect();

        $a = Assinatura::sole();
        $this->assertSame('ChatGPT', $a->produto->nome);
        $this->assertSame('OpenAI', $a->local->nome);
        $this->assertSame($this->bruno->id, $a->dono_id);
        $this->assertTrue($a->ativa);

        $this->actingAs($this->bruno)->put(route('assinaturas.update', $a), [...$dados, 'novo_produto' => null, 'produto_id' => $a->produto_id, 'valor' => 120, 'divisao' => 'repartido'])
            ->assertSessionHasNoErrors();
        $this->assertSame('120.00', $a->fresh()->valor);
        $this->assertNull($a->fresh()->dono_id);

        $this->actingAs($this->bruno)->post(route('assinaturas.alternar', $a))->assertRedirect();
        $this->assertFalse($a->fresh()->ativa);
    }

    public function test_gasto_pessoal_de_outra_pessoa_e_recusado()
    {
        $this->actingAs($this->ana)->post(route('assinaturas.store'), [
            'produto_id' => $this->drive->id,
            'pago_por_id' => $this->bruno->id,
            'divisao' => (string) $this->bruno->id,
            'valor' => 10,
            'dia_mes' => 5,
            'inicio' => '2026-12-05',
        ])->assertSessionHasErrors('pago_por_id');
        $this->assertSame(0, Assinatura::count());
    }
}
