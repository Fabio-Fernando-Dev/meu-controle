<?php

namespace Tests\Feature;

use App\Exceptions\FalhaLeitura;
use App\Jobs\ProcessarEnvio;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\Local;
use App\Models\LocalCnpj;
use App\Models\Produto;
use App\Models\User;
use App\Services\Nfce\ChaveNfce;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NfceTest extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        Storage::fake('local');
    }

    /** Chave válida: PR (41), dez/2026, CNPJ 12345678000190, modelo 65. */
    private static function chave(string $uf = '41', string $modelo = '65'): string
    {
        $base = $uf.'2612'.'12345678000190'.$modelo.'001'.'000001234'.'1'.'12345678';

        return $base.ChaveNfce::digito($base);
    }

    private static function qr(?string $chave = null, string $host = 'www.fazenda.pr.gov.br'): string
    {
        return "http://{$host}/nfce/qrcode?p=".($chave ?? self::chave()).'|2|1|1|ABCDEF0123456789';
    }

    private function envioComFoto(): Envio
    {
        Storage::disk('local')->put('envios/nota.jpg', 'foto');

        return Envio::create([
            'tipo' => 'foto',
            'status' => Envio::PROCESSANDO,
            'enviado_por_id' => $this->bruno->id,
            'arquivo' => 'envios/nota.jpg',
        ]);
    }

    private function fakeQr(?string $texto): void
    {
        Process::fake(['*zbarimg*' => $texto === null ? Process::result('', '', 4) : Process::result($texto."\n")]);
    }

    private function fakeSefaz(string $html): void
    {
        Http::fake(['*.fazenda.pr.gov.br/*' => Http::response($html, 200, ['Content-Type' => 'text/html; charset=utf-8'])]);
    }

    public function test_chave_valida_e_invalida()
    {
        $chave = ChaveNfce::doQr(self::qr());
        $this->assertSame(self::chave(), $chave->chave);
        $this->assertSame('12345678000190', $chave->cnpj());

        $errada = substr(self::chave(), 0, 43).((ChaveNfce::digito(substr(self::chave(), 0, 43)) + 1) % 10);
        $this->assertFalse(ChaveNfce::valida($errada));
        $this->expectExceptionMessage('dígito verificador');
        ChaveNfce::doQr(self::qr($errada));
    }

    public function test_recusa_outro_estado_outro_modelo_e_outro_site()
    {
        foreach ([
            [self::qr(self::chave('35')), 'outro estado'],
            [self::qr(self::chave('41', '55')), 'não é de uma NFC-e'],
            [self::qr(null, 'fazenda.pr.gov.br.golpe.com'), 'não é da SEFAZ-PR'],
            ['https://exemplo.com/qualquer', 'não é de uma NFC-e'],
        ] as [$texto, $mensagem]) {
            try {
                ChaveNfce::doQr($texto);
                $this->fail("Deveria recusar: {$texto}");
            } catch (FalhaLeitura $e) {
                $this->assertStringContainsString($mensagem, $e->getMessage());
            }
        }
    }

    public function test_foto_com_qr_le_os_itens_na_sefaz()
    {
        $this->fakeQr(self::qr());
        $this->fakeSefaz(file_get_contents(base_path('tests/fixtures/sefaz-pr-nfce.html')));
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status, (string) $envio->erro);
        $this->assertSame(self::chave(), $envio->chave_nfce);
        $d = $envio->dados_extraidos;
        $this->assertSame('sefaz', $d['fonte']);
        $this->assertSame('SUPERMERCADO EXEMPLO LTDA', $d['local']);
        $this->assertSame('12345678000190', $d['cnpj']);
        $this->assertSame('2026-12-05', $d['data']);
        $this->assertEquals(6.2, $d['desconto']);
        $this->assertCount(3, $d['itens']);
        $this->assertEquals(['descricao' => 'ARROZ TIPO 1 5KG', 'quantidade' => 2, 'unidade' => 'unid', 'preco_total' => 49.8], $d['itens'][0]);
        $this->assertEquals(['descricao' => 'BANANA CATURRA', 'quantidade' => 1.235, 'unidade' => 'kg', 'preco_total' => 7.4], $d['itens'][1]);
        $this->assertEquals(2199.0, $d['itens'][2]['preco_total']);
        $this->assertNull($envio->arquivo);
        Storage::disk('local')->assertMissing('envios/nota.jpg');
    }

    public function test_foto_sem_qr_falha_com_motivo()
    {
        $this->fakeQr(null);
        Http::fake();
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('QR code', $envio->erro);
        Http::assertNothingSent();
        Storage::disk('local')->assertMissing('envios/nota.jpg');
    }

    public function test_captcha_nao_e_contornado_e_a_chave_fica_guardada()
    {
        $this->fakeQr(self::qr());
        $this->fakeSefaz('<html><body><div class="g-recaptcha" data-sitekey="x"></div></body></html>');
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $envio->refresh();
        $this->assertSame(Envio::FALHOU, $envio->status);
        $this->assertStringContainsString('captcha', $envio->erro);
        $this->assertSame(self::chave(), $envio->chave_nfce);
        Http::assertSentCount(1);
    }

    public function test_sefaz_fora_do_ar()
    {
        $this->fakeQr(self::qr());
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('Não foi possível acessar', $envio->erro);
    }

    public function test_pagina_sem_itens()
    {
        $this->fakeQr(self::qr());
        $this->fakeSefaz('<html><body><p>Nota não encontrada</p></body></html>');
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('não mostrou os itens', $envio->erro);
    }

    public function test_nota_repetida_nem_consulta_a_sefaz()
    {
        Compra::create(['data' => now()->toDateString(), 'pago_por_id' => $this->bruno->id, 'chave_nfce' => self::chave()]);
        $this->fakeQr(self::qr());
        Http::fake();
        $envio = $this->envioComFoto();

        ProcessarEnvio::dispatchSync($envio);

        $this->assertSame(Envio::FALHOU, $envio->refresh()->status);
        $this->assertStringContainsString('já foi lançada', $envio->erro);
        Http::assertNothingSent();
    }

    public function test_local_pelo_cnpj_e_aprendizado_do_cnpj()
    {
        $cat = Categoria::create(['nome' => 'Mercearia']);
        $arroz = Produto::create(['nome' => 'Arroz', 'categoria_id' => $cat->id, 'unidade' => 'kg']);
        $condor = Local::create(['nome' => 'Condor']);
        $dados = [
            'fonte' => 'sefaz', 'cnpj' => '12345678000190', 'local' => 'SUPERMERCADO EXEMPLO LTDA',
            'data' => now()->toDateString(), 'desconto' => 0,
            'itens' => [['descricao' => 'ARROZ', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 10]],
        ];
        $novo = fn () => Envio::create([
            'tipo' => 'foto', 'status' => Envio::AGUARDANDO_REVISAO, 'enviado_por_id' => $this->bruno->id,
            'dados_extraidos' => $dados,
        ]);

        // 1ª nota: CNPJ desconhecido, o nome da nota não bate com nenhum local.
        $primeiro = $novo();
        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $primeiro->id]))
            ->assertInertia(fn (Assert $p) => $p
                ->where('envio.fonte', 'sefaz')
                ->where('inicial.local_id', null)
                ->where('inicial.local_nome', 'SUPERMERCADO EXEMPLO LTDA'));

        // Ao confirmar com o local escolhido, o CNPJ é aprendido.
        $this->actingAs($this->bruno)->post(route('compras.store'), [
            'data' => now()->toDateString(),
            'local_id' => $condor->id,
            'pago_por_id' => $this->bruno->id,
            'divisao_padrao' => 'repartido',
            'envio_id' => $primeiro->id,
            'itens' => [['produto_id' => $arroz->id, 'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => 10, 'divisao' => 'repartido']],
        ])->assertSessionHasNoErrors();
        $this->assertSame($condor->id, LocalCnpj::where('cnpj', '12345678000190')->value('local_id'));

        // 2ª nota do mesmo CNPJ: o local já vem certo.
        $segundo = $novo();
        $this->actingAs($this->bruno)->get(route('compras.create', ['envio' => $segundo->id]))
            ->assertInertia(fn (Assert $p) => $p
                ->where('inicial.local_id', $condor->id)
                ->where('inicial.local_nome', 'Condor'));
    }
}
