<?php

namespace Tests\Feature;

use App\Jobs\ProcessarEnvio;
use App\Models\Envio;
use App\Models\User;
use App\Models\UsoApi;
use App\Services\Claude\ClienteClaude;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ClaudeFalso;
use Tests\TestCase;

class AudioTest extends TestCase
{
    use RefreshDatabase;

    private const FALA = 'Comprei ontem no Condor dois quilos de banana por doze reais e um pacote de café.';

    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        Storage::fake('local');
    }

    private function whisper(string $saida, int $codigo = 0): void
    {
        Process::fake(['*transcrever.py*' => Process::result($saida, '', $codigo)]);
    }

    private function claude(?array $resposta): ClaudeFalso
    {
        $falso = new ClaudeFalso($resposta);
        $this->app->instance(ClienteClaude::class, $falso);

        return $falso;
    }

    private static function compra(array $extra = []): array
    {
        return array_merge([
            'legivel' => true,
            'local' => 'Condor',
            'cnpj' => null,
            'data' => now()->subDay()->toDateString(),
            'chave_nfce' => null,
            'itens' => [
                ['descricao' => 'Banana', 'quantidade' => 2, 'unidade' => 'kg', 'preco_total' => 12],
                ['descricao' => 'Café', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => null],
            ],
            'desconto' => 0,
            'total' => null,
            'observacao' => null,
        ], $extra);
    }

    private function envioDeAudio(): Envio
    {
        Storage::disk('local')->put('envios/audio.opus', 'audio');

        return Envio::create([
            'tipo' => 'audio',
            'status' => Envio::PROCESSANDO,
            'enviado_por_id' => $this->bruno->id,
            'arquivo' => 'envios/audio.opus',
        ]);
    }

    public function test_audio_vira_compra_para_revisar()
    {
        $this->whisper(json_encode(['texto' => self::FALA, 'duracao' => 6.2]));
        $falso = $this->claude(self::compra());
        $envio = $this->envioDeAudio();

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status, (string) $envio->erro);
        $d = $envio->dados_extraidos;
        $this->assertSame('claude', $d['fonte']);
        $this->assertSame(self::FALA, $d['transcricao']);
        $this->assertSame('Condor', $d['local']);
        $this->assertSame(now()->subDay()->toDateString(), $d['data']);
        $this->assertEquals(['descricao' => 'Banana', 'quantidade' => 2, 'unidade' => 'kg', 'preco_total' => 12, 'categoria' => null], $d['itens'][0]);
        $this->assertEquals(0, $d['itens'][1]['preco_total']);
        $this->assertSame(['Sem preço: Café. Complete na revisão.'], $d['avisos']);
        Storage::disk('local')->assertMissing('envios/audio.opus');

        // O Claude recebeu a transcrição e a data de hoje; o custo ficou registrado como áudio.
        $this->assertStringContainsString(now()->toDateString(), $falso->chamadas[0]['sistema']);
        $this->assertStringContainsString(self::FALA, $falso->chamadas[0]['conteudo'][0]->text);
        $this->assertSame('audio', UsoApi::sole()->tipo);
        Process::assertRan(fn ($p) => str_contains(implode(' ', (array) $p->command), '--modelo small'));
    }

    public function test_audio_longo_e_recusado_sem_chamar_o_claude()
    {
        $this->whisper(json_encode(['erro' => 'longo', 'duracao' => 420]), 2);
        $falso = $this->claude(self::compra());
        $envio = $this->envioDeAudio();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('mais de 5 minutos', $envio->erro);
        $this->assertSame([], $falso->chamadas);
        Storage::disk('local')->assertMissing('envios/audio.opus');
    }

    public function test_audio_sem_fala()
    {
        $this->whisper(json_encode(['texto' => '', 'duracao' => 3]));
        $envio = $this->envioDeAudio();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('Não entendi nada', $envio->erro);
    }

    public function test_whisper_nao_instalado()
    {
        $this->whisper('', 127);
        $envio = $this->envioDeAudio();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('Whisper não está instalado', $envio->erro);
    }

    public function test_texto_que_nao_e_compra()
    {
        $this->whisper(json_encode(['texto' => 'Oi, tudo bem? Me liga depois.', 'duracao' => 2]));
        $this->claude(self::compra(['legivel' => false, 'itens' => []]));
        $envio = $this->envioDeAudio();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('não conseguiu ler os itens neste áudio', $envio->erro);
    }

    public function test_revisao_mostra_a_transcricao()
    {
        $envio = Envio::create([
            'tipo' => 'audio', 'status' => Envio::AGUARDANDO_REVISAO, 'enviado_por_id' => $this->bruno->id,
            'dados_extraidos' => ['fonte' => 'claude', 'transcricao' => self::FALA, 'avisos' => [],
                'itens' => [['descricao' => 'Banana', 'quantidade' => 2, 'unidade' => 'kg', 'preco_total' => 12]]],
        ]);

        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $envio->id]))
            ->assertInertia(fn (Assert $p) => $p->where('envio.transcricao', self::FALA));
    }
}
