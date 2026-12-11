<?php

namespace Tests\Feature;

use App\Jobs\ProcessarEnvio;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\LocalCnpj;
use App\Models\Produto;
use App\Models\ProdutoAlias;
use App\Models\User;
use App\Services\Claude\ClienteClaude;
use App\Services\Nfce\ChaveNfce;
use App\Services\SaldoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Support\ClaudeFalso;
use Tests\TestCase;

/** Fluxos completos da fase 3: enviar → processar → revisar → confirmar (Claude, SEFAZ e Whisper simulados). */
class FluxoFase3Test extends TestCase
{
    use RefreshDatabase;

    private User $bruno;

    private User $ana;

    private Categoria $mercearia;

    private Produto $arroz;

    private Produto $banana;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->bruno = User::factory()->create(['name' => 'Bruno', 'usuario' => 'bruno']);
        $this->ana = User::factory()->create(['name' => 'Ana', 'usuario' => 'ana']);
        $this->mercearia = Categoria::create(['nome' => 'Mercearia']);
        $horti = Categoria::create(['nome' => 'Hortifrúti']);
        $this->arroz = Produto::create(['nome' => 'Arroz', 'categoria_id' => $this->mercearia->id, 'unidade' => 'kg']);
        $this->banana = Produto::create(['nome' => 'Banana', 'categoria_id' => $horti->id, 'unidade' => 'kg']);
    }

    private static function chave(string $numero = '000001234'): string
    {
        $base = '41'.'2612'.'12345678000190'.'65'.'001'.$numero.'1'.'12345678';

        return $base.ChaveNfce::digito($base);
    }

    private function sefaz(string $chave): void
    {
        Process::fake(['*zbarimg*' => Process::result("http://www.fazenda.pr.gov.br/nfce/qrcode?p={$chave}|2|1|1|ABCDEF0123456789\n")]);
        Http::fake(['*.fazenda.pr.gov.br/*' => Http::response(file_get_contents(base_path('tests/fixtures/sefaz-pr-nfce.html')), 200, ['Content-Type' => 'text/html; charset=utf-8'])]);
    }

    private function enviar(User $quem, string $tipo = 'foto'): Envio
    {
        $arquivo = $tipo === 'foto'
            ? UploadedFile::fake()->image('nota.jpg', 600, 1400)
            : UploadedFile::fake()->create('PTT-WA0001.opus', 50, 'audio/ogg');

        // Fila síncrona nos testes: o envio já sai processado.
        $this->actingAs($quem)->post(route('envios.store'), [
            'tipo' => $tipo, 'arquivo' => $arquivo, 'pago_por_id' => $quem->id, 'divisao_padrao' => 'repartido',
        ])->assertSessionHasNoErrors();

        $envio = Envio::latest('id')->firstOrFail();
        $this->assertSame(Envio::AGUARDANDO_REVISAO, $envio->status, (string) $envio->erro);
        $this->assertNull($envio->arquivo);
        $this->assertSame([], Storage::disk('local')->allFiles('envios'));

        return $envio;
    }

    /** @return array<string, mixed> formulário de revisão preenchido */
    private function revisao(Envio $envio, User $quem): array
    {
        $pagina = $this->actingAs($quem)->get(route('compras.create', ['envio' => $envio->id]))->assertOk()->viewData('page');

        return $pagina['props']['inicial'];
    }

    /** Envia o formulário de revisão como a tela enviaria. */
    private function confirmar(Envio $envio, User $quem, array $inicial): TestResponse
    {
        return $this->actingAs($quem)->post(route('compras.store'), [
            'data' => $inicial['data'],
            'local_id' => $inicial['local_id'],
            'local_nome' => $inicial['local_nome'],
            'pago_por_id' => $inicial['pago_por_id'],
            'divisao_padrao' => $inicial['divisao_padrao'],
            'desconto' => $inicial['desconto'],
            'envio_id' => $envio->id,
            'itens' => array_map(fn (array $i) => [
                'produto_id' => $i['produto_id'],
                'novo_produto' => $i['produto_id'] ? null : $i['novo_produto'],
                'descricao_original' => $i['descricao_original'],
                'quant_embalagem' => $i['quant_embalagem'],
                'num_embalagens' => $i['num_embalagens'],
                'preco_embalagem' => $i['preco_embalagem'],
                'divisao' => $i['divisao'],
            ], $inicial['itens']),
        ]);
    }

    public function test_foto_pela_sefaz_de_ponta_a_ponta_e_segunda_nota_ja_vem_certa()
    {
        $this->sefaz(self::chave());
        $envio = $this->enviar($this->bruno);

        $inicial = $this->revisao($envio, $this->bruno);
        $this->assertSame($this->arroz->id, $inicial['itens'][0]['produto_id']);
        $this->assertTrue($inicial['itens'][0]['sugerido']);
        $this->assertSame($this->banana->id, $inicial['itens'][1]['produto_id']);
        $this->assertNull($inicial['itens'][2]['produto_id']); // TV: produto novo
        $inicial['itens'][2]['novo_produto']['nome'] = 'Televisão';
        $inicial['itens'][2]['novo_produto']['categoria_id'] = $this->mercearia->id;

        $this->confirmar($envio, $this->bruno, $inicial)->assertSessionHasNoErrors()->assertRedirect();

        $compra = Compra::sole();
        $this->assertSame('foto', $compra->origem);
        $this->assertSame(self::chave(), $compra->chave_nfce);
        $this->assertSame(Envio::CONCLUIDO, $envio->fresh()->status);
        $this->assertCount(3, $compra->itens);
        $this->assertSame($compra->local_id, LocalCnpj::where('cnpj', '12345678000190')->value('local_id'));
        $this->assertEqualsCanonicalizing(['arroz tipo 1 5kg', 'banana caturra', 'tv 50 polegadas'], ProdutoAlias::pluck('alias')->all());

        // Segunda nota do mesmo mercado: local pelo CNPJ e produtos pelos nomes aprendidos.
        $this->sefaz(self::chave('000009999'));
        $segunda = $this->enviar($this->bruno);
        $inicial = $this->revisao($segunda, $this->bruno);
        $this->assertSame($compra->local_id, $inicial['local_id']);
        $this->assertSame([false, false, false], array_column($inicial['itens'], 'sugerido'));
        $this->assertSame(Produto::where('nome', 'Televisão')->value('id'), $inicial['itens'][2]['produto_id']);
    }

    public function test_foto_pelo_claude_de_ponta_a_ponta_com_custo()
    {
        Process::fake(['*zbarimg*' => Process::result('', '', 4)]);
        $this->app->instance(ClienteClaude::class, new ClaudeFalso([
            'legivel' => true, 'local' => 'Mercado Bom', 'cnpj' => null, 'data' => '2026-12-09', 'chave_nfce' => null,
            'itens' => [
                ['descricao' => 'ARROZ TIPO 1 5KG', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 25.0, 'categoria' => 'Mercearia'],
                ['descricao' => 'DETERG YPE 500ML', 'quantidade' => 1, 'unidade' => 'unid', 'preco_total' => 3.0, 'categoria' => 'Mercearia'],
            ],
            'desconto' => 0, 'total' => 28.0, 'observacao' => null,
        ]));

        $envio = $this->enviar($this->bruno);
        $inicial = $this->revisao($envio, $this->bruno);
        $this->assertSame($this->arroz->id, $inicial['itens'][0]['produto_id']);
        $this->assertSame($this->mercearia->id, $inicial['itens'][1]['novo_produto']['categoria_id']);

        $this->confirmar($envio, $this->bruno, $inicial)->assertSessionHasNoErrors();
        $this->assertSame(28.0, (float) Compra::sole()->itens->sum('preco_total'));

        $this->actingAs($this->ana)->get(route('uso-api.edit'))
            ->assertInertia(fn (Assert $p) => $p->where('mes.leituras', 1)->where('mes.usd', 0.028)->where('ultimas.0.quem', 'Bruno'));
    }

    public function test_audio_de_ponta_a_ponta_completando_o_preco()
    {
        Process::fake(['*transcrever.py*' => Process::result(json_encode(['texto' => 'Comprei banana e arroz no Condor.', 'duracao' => 4.0]))]);
        $this->app->instance(ClienteClaude::class, new ClaudeFalso([
            'legivel' => true, 'local' => 'Condor', 'cnpj' => null, 'data' => null, 'chave_nfce' => null,
            'itens' => [
                ['descricao' => 'Banana', 'quantidade' => 1, 'unidade' => 'kg', 'preco_total' => 6.0, 'categoria' => null],
                ['descricao' => 'Arroz', 'quantidade' => 5, 'unidade' => 'kg', 'preco_total' => null, 'categoria' => null],
            ],
            'desconto' => 0, 'total' => null, 'observacao' => null,
        ]));

        $envio = $this->enviar($this->bruno, 'audio');
        $inicial = $this->revisao($envio, $this->bruno);
        $this->assertSame(now()->toDateString(), $inicial['data']);
        $this->assertSame([$this->banana->id, $this->arroz->id], array_column($inicial['itens'], 'produto_id'));
        $this->assertEquals(0, $inicial['itens'][1]['preco_embalagem']);
        $inicial['itens'][1]['preco_embalagem'] = 27.5;

        $this->confirmar($envio, $this->bruno, $inicial)->assertSessionHasNoErrors();
        $compra = Compra::sole();
        $this->assertSame('audio', $compra->origem);
        $this->assertEquals(33.5, $compra->itens->sum('preco_total'));
    }

    public function test_erro_inesperado_marca_falha_e_apaga_o_arquivo()
    {
        Storage::disk('local')->put('envios/x.jpg', 'foto');
        $envio = Envio::create(['tipo' => 'foto', 'status' => Envio::PROCESSANDO, 'enviado_por_id' => $this->bruno->id, 'arquivo' => 'envios/x.jpg']);

        (new ProcessarEnvio($envio))->failed(new RuntimeException('tempo esgotado'));

        $envio->refresh();
        $this->assertSame(Envio::FALHOU, $envio->status);
        $this->assertStringContainsString('Erro inesperado', (string) $envio->erro);
        $this->assertNull($envio->arquivo);
        Storage::disk('local')->assertMissing('envios/x.jpg');
    }

    public function test_nao_da_para_confirmar_envio_alheio_nem_a_mesma_nota_duas_vezes()
    {
        $this->sefaz(self::chave());
        $envio = $this->enviar($this->bruno);
        $inicial = $this->revisao($envio, $this->bruno);
        $inicial['itens'][2]['novo_produto']['categoria_id'] = $this->mercearia->id;

        // A Ana manda o envio do Bruno direto no formulário.
        $this->confirmar($envio, $this->ana, [...$inicial, 'pago_por_id' => $this->ana->id])->assertNotFound();
        $this->assertSame(0, Compra::count());

        $this->confirmar($envio, $this->bruno, $inicial)->assertSessionHasNoErrors();
        // O mesmo envio de novo: já concluído.
        $this->confirmar($envio, $this->bruno, $inicial)->assertNotFound();

        // Outro envio com a mesma chave (criado antes do primeiro ser confirmado).
        $copia = Envio::create([
            'tipo' => 'foto', 'status' => Envio::AGUARDANDO_REVISAO, 'enviado_por_id' => $this->bruno->id,
            'chave_nfce' => self::chave(), 'dados_extraidos' => $envio->dados_extraidos,
        ]);
        $this->confirmar($copia, $this->bruno, $inicial)->assertSessionHasErrors('envio_id');
        $this->assertSame(1, Compra::count());
    }

    public function test_saldo_so_muda_depois_de_confirmar()
    {
        $saldo = fn () => app(SaldoService::class)->calcular($this->bruno, $this->ana)['saldo'];
        $this->sefaz(self::chave());

        $envio = $this->enviar($this->bruno);
        $this->assertEquals(0, $saldo());

        $inicial = $this->revisao($envio, $this->bruno);
        $inicial['itens'][2]['novo_produto']['categoria_id'] = $this->mercearia->id;
        $this->confirmar($envio, $this->bruno, $inicial)->assertSessionHasNoErrors();

        $this->assertNotEquals(0, $saldo());
    }

    public function test_nenhum_teste_chama_rede_ou_programa_de_verdade()
    {
        // Sem simulação, o TestCase bloqueia programas externos e acessos à internet.
        $this->assertThrows(fn () => Process::run(['zbarimg', '--version']), RuntimeException::class);
        $this->assertThrows(fn () => Http::get('https://www.fazenda.pr.gov.br/'), RuntimeException::class);
    }
}
