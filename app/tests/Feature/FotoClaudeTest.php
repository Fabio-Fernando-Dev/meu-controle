<?php

namespace Tests\Feature;

use Anthropic\Beta\Messages\BetaImageBlockParam;
use App\Jobs\ProcessarEnvio;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\User;
use App\Models\UsoApi;
use App\Services\Claude\ClienteClaude;
use App\Services\Nfce\ChaveNfce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ClaudeFalso;
use Tests\TestCase;

class FotoClaudeTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        Storage::fake('local');
        Http::preventStrayRequests();
        Process::fake(['*zbarimg*' => Process::result('', '', 4)]); // sem QR legível
    }

    private static function chave(): string
    {
        $base = '41'.'2612'.'78143435000182'.'65'.'014'.'000200835'.'1'.'16377494';

        return $base.ChaveNfce::digito($base);
    }

    /** @param array<string, mixed> $extra */
    private static function leitura(array $extra = []): array
    {
        return array_merge([
            'legivel' => true,
            'local' => 'Cavalin Bora & Cia Ltda',
            'cnpj' => '78.143.435/0001-82',
            'data' => '2026-12-09',
            'chave_nfce' => self::chave(),
            'itens' => [
                ['descricao' => 'File Sobrecoxa Seara', 'quantidade' => 0.638, 'unidade' => 'kg', 'preco_total' => 12.70],
                ['descricao' => 'Cafe 3 Coracoes 500g', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 26.90],
            ],
            'desconto' => 0,
            'total' => 39.60,
            'observacao' => null,
        ], $extra);
    }

    private function claude(?array $resposta, ?string $motivo = 'end_turn'): ClaudeFalso
    {
        $falso = new ClaudeFalso($resposta, $motivo);
        $this->app->instance(ClienteClaude::class, $falso);

        return $falso;
    }

    private function envioComFoto(int $largura = 600, int $altura = 1400): Envio
    {
        Storage::disk('local')->put('envios/nota.jpg', UploadedFile::fake()->image('nota.jpg', $largura, $altura)->getContent());

        return Envio::create([
            'tipo' => 'foto',
            'status' => Envio::PROCESSANDO,
            'enviado_por_id' => $this->bruno->id,
            'arquivo' => 'envios/nota.jpg',
        ]);
    }

    public function test_sem_qr_a_foto_vai_para_o_claude()
    {
        $falso = $this->claude(self::leitura());
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status, (string) $envio->erro);
        $d = $envio->dados_extraidos;
        $this->assertSame('claude', $d['fonte']);
        $this->assertSame(self::chave(), $envio->chave_nfce);
        $this->assertSame('78143435000182', $d['cnpj']);
        $this->assertSame('2026-12-09', $d['data']);
        $this->assertCount(2, $d['itens']);
        $this->assertEquals(['descricao' => 'File Sobrecoxa Seara', 'quantidade' => 0.638, 'unidade' => 'kg', 'preco_total' => 12.7, 'categoria' => null], $d['itens'][0]);
        $this->assertStringContainsString('QR code', $d['avisos'][0]);
        $this->assertStringContainsString('lida pela foto', $d['avisos'][0]);

        // A imagem foi como JPEG em base64; o arquivo foi apagado.
        $imagem = $falso->chamadas[0]['conteudo'][0];
        $this->assertInstanceOf(BetaImageBlockParam::class, $imagem);
        $this->assertSame('image/jpeg', $imagem->source->mediaType);
        Storage::disk('local')->assertMissing('envios/nota.jpg');

        // Custo registrado: 2000 tokens de entrada × US$ 4/M + 1000 de saída × US$ 20/M.
        $uso = UsoApi::sole();
        $this->assertSame('foto', $uso->tipo);
        $this->assertSame($this->bruno->id, $uso->user_id);
        $this->assertEquals(0.028, (float) $uso->custo_usd);
    }

    public function test_foto_grande_e_reduzida_antes_do_envio()
    {
        $falso = $this->claude(self::leitura());

        ProcessarEnvio::dispatchSync($this->envioComFoto(1500, 4000));

        $jpeg = base64_decode($falso->chamadas[0]['conteudo'][0]->source->data);
        [$largura, $altura] = getimagesizefromstring($jpeg);
        $this->assertSame(2576, $altura);
        $this->assertSame(966, $largura);
    }

    public function test_chave_impressa_invalida_e_descartada()
    {
        $errada = substr(self::chave(), 0, 43).((ChaveNfce::digito(substr(self::chave(), 0, 43)) + 1) % 10);
        $this->claude(self::leitura(['chave_nfce' => $errada]));
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status);
        $this->assertNull($envio->chave_nfce);
        $this->assertSame('78143435000182', $envio->dados_extraidos['cnpj']);
        $this->assertStringContainsString('chave da NFC-e lida nesta foto não confere', implode(' ', $envio->dados_extraidos['avisos']));
    }

    public function test_nota_repetida_pela_chave_impressa()
    {
        Compra::create(['data' => '2026-12-09', 'pago_por_id' => $this->bruno->id, 'chave_nfce' => self::chave()]);
        $this->claude(self::leitura());
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('já foi lançada', $envio->erro);
    }

    public function test_aviso_quando_o_total_nao_bate()
    {
        $this->claude(self::leitura(['total' => 45.00, 'observacao' => 'Último item cortado na foto.']));
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $avisos = implode(' | ', $envio->refresh()->dados_extraidos['avisos']);
        $this->assertStringContainsString('(R$ 39,60) não bate com o total da nota (R$ 45,00)', $avisos);
        $this->assertStringContainsString('Último item cortado', $avisos);
    }

    public function test_foto_ilegivel_falha_com_os_dois_motivos()
    {
        $this->claude(self::leitura(['legivel' => false, 'itens' => [], 'observacao' => 'Foto tremida.']));
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::FALHOU, $envio->status);
        $this->assertStringContainsString('QR code', $envio->erro);
        $this->assertStringContainsString('não conseguiu ler os itens nesta foto. Foto tremida.', $envio->erro);
    }

    public function test_recusa_do_claude()
    {
        $this->claude(self::leitura(), 'refusal');
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('recusou', $envio->erro);
        $this->assertSame(1, UsoApi::count()); // a chamada custou mesmo assim
    }

    public function test_sem_chave_da_api_configurada()
    {
        $this->app->instance(ClienteClaude::class, new ClienteClaude); // cliente real, sem chave
        config(['services.anthropic.key' => null]);
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('ANTHROPIC_API_KEY', $envio->erro);
    }

    public function test_chave_do_qr_vale_mais_que_a_impressa_quando_a_sefaz_falha()
    {
        Process::fake(['*zbarimg*' => Process::result('http://www.fazenda.pr.gov.br/nfce/qrcode?p='.self::chave().'|2|1|1|ABC')]);
        Http::fake(['*' => Http::response('<html><body><div class="g-recaptcha"></div></body></html>')]);
        $outra = '41'.'2612'.'78143435000182'.'65'.'014'.'000200999'.'1'.'16377494';
        $this->claude(self::leitura(['chave_nfce' => $outra.ChaveNfce::digito($outra)]));
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status);
        $this->assertSame(self::chave(), $envio->chave_nfce);
        $this->assertStringContainsString('captcha', $envio->dados_extraidos['avisos'][0]);
    }

    public function test_revisao_mostra_origem_e_avisos()
    {
        $envio = Envio::create([
            'tipo' => 'foto', 'status' => Envio::AGUARDANDO_REVISAO, 'enviado_por_id' => $this->bruno->id,
            'dados_extraidos' => ['fonte' => 'claude', 'itens' => self::leitura()['itens'], 'avisos' => ['Confira o total.']],
        ]);

        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $envio->id]))
            ->assertInertia(fn (Assert $p) => $p
                ->where('envio.fonte', 'claude')
                ->where('envio.avisos', ['Confira o total.']));
    }
}
