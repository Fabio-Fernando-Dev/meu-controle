<?php

namespace Tests\Feature;

use App\Jobs\ProcessarEnvio;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\Produto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EnvioTest extends TestCase
{
    use RefreshDatabase;

    private const CHAVE = '41261212345678000199650010000012341000012345';

    private User $bruno;

    private User $ana;

    private Produto $arroz;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana', 'usuario' => 'ana']);
        $cat = Categoria::create(['nome' => 'Mercearia']);
        $this->arroz = Produto::create(['nome' => 'Arroz', 'categoria_id' => $cat->id, 'unidade' => 'kg']);
    }

    private function envio(array $extra = []): Envio
    {
        return Envio::create(array_merge([
            'tipo' => 'foto',
            'status' => Envio::AGUARDANDO_REVISAO,
            'enviado_por_id' => $this->bruno->id,
            'pago_por_id' => $this->bruno->id,
            'dados_extraidos' => [
                'data' => now()->toDateString(),
                'local' => 'Mercado Novo',
                'itens' => [['descricao' => 'ARROZ', 'quantidade' => 5, 'unidade' => 'kg', 'preco_total' => 30]],
            ],
        ], $extra));
    }

    public function test_envio_so_aparece_para_quem_enviou()
    {
        $envio = $this->envio();

        $this->actingAs($this->bruno)->get(route('envios.index'))
            ->assertInertia(fn (Assert $p) => $p->component('envios/Index')->has('envios', 1));
        $this->actingAs($this->ana)->get(route('envios.index'))
            ->assertInertia(fn (Assert $p) => $p->has('envios', 0));
        $this->actingAs($this->ana)->get(route('compras.create', ['envio' => $envio->id]))->assertNotFound();
        $this->actingAs($this->ana)->delete(route('envios.destroy', $envio))->assertNotFound();
    }

    public function test_painel_mostra_envios_aguardando()
    {
        $this->envio();
        $this->envio(['status' => Envio::FALHOU, 'erro' => 'x']);

        $this->actingAs($this->bruno)->get(route('dashboard'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('envios.aguardando', 1)
                ->where('envios.falharam', 1)
                ->where('envios.processando', 0));
    }

    public function test_job_deixa_aguardando_revisao_e_apaga_o_arquivo()
    {
        Storage::fake('local');
        Storage::disk('local')->put('envios/nota.jpg', 'conteudo');
        $envio = $this->envio(['status' => Envio::PROCESSANDO, 'arquivo' => 'envios/nota.jpg']);

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status);
        $this->assertNull($envio->arquivo);
        Storage::disk('local')->assertMissing('envios/nota.jpg');
    }

    public function test_job_falha_sem_leitura_e_apaga_o_arquivo()
    {
        Storage::fake('local');
        Storage::disk('local')->put('envios/audio.ogg', 'conteudo');
        $envio = $this->envio(['tipo' => 'audio', 'status' => Envio::PROCESSANDO, 'arquivo' => 'envios/audio.ogg', 'dados_extraidos' => null]);

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::FALHOU, $envio->status);
        $this->assertStringContainsString('áudio', $envio->erro);
        Storage::disk('local')->assertMissing('envios/audio.ogg');
    }

    public function test_job_recusa_nota_repetida()
    {
        Compra::create(['data' => now()->toDateString(), 'pago_por_id' => $this->bruno->id, 'chave_nfce' => self::CHAVE]);
        $envio = $this->envio(['status' => Envio::PROCESSANDO, 'chave_nfce' => self::CHAVE]);

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('já foi lançada', $envio->erro);
    }

    public function test_formulario_vem_preenchido_com_o_que_foi_lido()
    {
        $envio = $this->envio();

        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $envio->id]))
            ->assertInertia(fn (Assert $p) => $p
                ->component('compras/Form')
                ->where('envio.id', $envio->id)
                ->where('inicial.local_nome', 'Mercado Novo')
                ->where('inicial.itens.0.produto_id', $this->arroz->id)
                ->where('inicial.itens.0.preco_embalagem', 30));
    }

    public function test_confirmar_revisao_cria_compra_e_conclui_envio()
    {
        $envio = $this->envio(['chave_nfce' => self::CHAVE]);

        $this->actingAs($this->bruno)->post(route('compras.store'), [
            'data' => now()->toDateString(),
            'local_nome' => 'Mercado Novo',
            'pago_por_id' => $this->bruno->id,
            'divisao_padrao' => 'repartido',
            'envio_id' => $envio->id,
            'itens' => [['produto_id' => $this->arroz->id, 'quant_embalagem' => 5, 'num_embalagens' => 1, 'preco_embalagem' => 30, 'divisao' => 'repartido']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $envio->refresh();
        $compra = Compra::firstOrFail();
        $this->assertSame(Envio::CONCLUIDO, $envio->status);
        $this->assertSame($compra->id, $envio->compra_id);
        $this->assertSame('foto', $compra->origem);
        $this->assertSame(self::CHAVE, $compra->chave_nfce);
        $this->assertSame('confirmada', $compra->status);

        // Já concluído: não dá para revisar de novo.
        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $envio->id]))->assertNotFound();
    }

    public function test_descartar_envio()
    {
        $envio = $this->envio();

        $this->actingAs($this->bruno)->delete(route('envios.destroy', $envio))->assertRedirect();
        $this->assertModelMissing($envio);
    }

    public function test_enviar_foto_cria_envio_e_poe_na_fila()
    {
        Storage::fake('local');
        Queue::fake();

        $this->actingAs($this->ana)->post(route('envios.store'), [
            'tipo' => 'foto',
            'arquivo' => UploadedFile::fake()->image('nota.jpg', 800, 1600),
            'pago_por_id' => $this->ana->id,
            'divisao_padrao' => (string) $this->bruno->id,
        ])->assertSessionHasNoErrors()->assertRedirect(route('envios.index'));

        $envio = Envio::firstOrFail();
        $this->assertSame('foto', $envio->tipo);
        $this->assertSame(Envio::PROCESSANDO, $envio->status);
        $this->assertSame($this->ana->id, $envio->enviado_por_id);
        $this->assertSame($this->bruno->id, $envio->dono_padrao_id);
        $this->assertStringStartsWith('envios/', $envio->arquivo);
        Storage::disk('local')->assertExists($envio->arquivo);
        Queue::assertPushed(ProcessarEnvio::class, fn (ProcessarEnvio $job) => $job->envio->is($envio));
    }

    public function test_enviar_audio_do_whatsapp()
    {
        Storage::fake('local');
        Queue::fake();

        $this->actingAs($this->bruno)->post(route('envios.store'), [
            'tipo' => 'audio',
            'arquivo' => UploadedFile::fake()->create('PTT-20261210-WA0001.opus', 300, 'audio/ogg'),
            'pago_por_id' => $this->bruno->id,
            'divisao_padrao' => 'repartido',
        ])->assertSessionHasNoErrors();

        $envio = Envio::firstOrFail();
        $this->assertSame('audio', $envio->tipo);
        $this->assertNull($envio->dono_padrao_id);
        Queue::assertPushed(ProcessarEnvio::class);
    }

    public function test_upload_invalido_e_recusado()
    {
        Storage::fake('local');
        Queue::fake();
        $base = ['pago_por_id' => $this->bruno->id, 'divisao_padrao' => 'repartido'];

        // Foto em formato errado.
        $this->actingAs($this->bruno)->post(route('envios.store'), $base + [
            'tipo' => 'foto', 'arquivo' => UploadedFile::fake()->create('nota.pdf', 100, 'application/pdf'),
        ])->assertSessionHasErrors('arquivo');

        // Foto grande demais (> 15 MB).
        $this->actingAs($this->bruno)->post(route('envios.store'), $base + [
            'tipo' => 'foto', 'arquivo' => UploadedFile::fake()->image('nota.jpg')->size(16 * 1024),
        ])->assertSessionHasErrors('arquivo');

        // "Áudio" que é imagem.
        $this->actingAs($this->bruno)->post(route('envios.store'), $base + [
            'tipo' => 'audio', 'arquivo' => UploadedFile::fake()->create('audio.mp3', 10, 'image/png'),
        ])->assertSessionHasErrors('arquivo');

        // Pagador que não existe.
        $this->actingAs($this->bruno)->post(route('envios.store'), [
            'tipo' => 'foto', 'arquivo' => UploadedFile::fake()->image('nota.jpg'),
            'pago_por_id' => 999, 'divisao_padrao' => 'repartido',
        ])->assertSessionHasErrors('pago_por_id');

        $this->assertSame(0, Envio::count());
        Queue::assertNothingPushed();
    }

    public function test_aviso_de_fila_parada()
    {
        $this->envio(['status' => Envio::PROCESSANDO])->forceFill(['created_at' => now()->subMinutes(5)])->save();

        $this->actingAs($this->bruno)->get(route('envios.index'))
            ->assertInertia(fn (Assert $p) => $p->where('fila_parada', true));
    }
}
