<?php

namespace Tests\Feature;

use App\Importacao\ImportadorPlanilhas;
use App\Models\Assinatura;
use App\Models\Compra;
use App\Models\ItemCompra;
use App\Models\Pendencia;
use App\Models\Produto;
use App\Models\Reembolso;
use App\Models\Transferencia;
use App\Models\User;
use App\Services\SaldoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PlanilhasDeTeste;
use Tests\TestCase;

/** Regras de importação do DESIGN.md, seção 9, com planilhas pequenas geradas no teste. */
class ImportadorPlanilhasTest extends TestCase
{
    use PlanilhasDeTeste;
    use RefreshDatabase;

    private User $fabio;

    private User $joice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fabio = User::factory()->create(['name' => 'Fabio', 'usuario' => 'fabio']);
        $this->joice = User::factory()->create(['name' => 'Joice', 'usuario' => 'joice']);
    }

    private function importar(array $casa, array $pessoal = []): array
    {
        [$arquivoCasa, $arquivoPessoal] = $this->planilhas($casa, $pessoal);

        return (new ImportadorPlanilhas($arquivoCasa, $arquivoPessoal))->executar();
    }

    private function produto(string $nome): Produto
    {
        return Produto::with('categoria')->where('nome', $nome)->sole();
    }

    public function test_compras_da_casa_divisoes_e_saldo()
    {
        $this->importar([
            'Itens' => [
                $this->item('Arroz', 'Mercearia', 'kg'),
                $this->item('Óleo de Motor', 'Produtos para o Carro', 'l'),
            ],
            'Entradas' => [
                $this->entradaCasa('2026-03-05', 'Arroz', 'Mercado A', 'Mercearia', 5, 1, 30, 'Fabio', 'Repartido', 'kg'),
                $this->entradaCasa('2026-03-05', 'Detergente', 'Mercado A', 'Limpeza', 1, 2, 3, 'Fabio', 'Joice'),
                $this->entradaCasa('2026-03-05', 'Óleo de Motor', 'Mercado A', 'Produtos para o Carro', 1, 1, 40, 'Fabio', 'Fabio', 'l'),
                $this->entradaCasa('2026-03-06', 'Arroz', 'Mercado B', 'Mercearia', 1, 1, 10, 'Joice', 'Ponderado', 'kg', valorFabio: 7),
            ],
        ]);

        // agrupadas por data + local + quem pagou
        $this->assertSame(2, Compra::count());
        $this->assertSame(4, ItemCompra::count());
        $mercadoA = Compra::whereHas('local', fn ($q) => $q->where('nome', 'Mercado A'))->with('itens')->sole();
        $this->assertCount(3, $mercadoA->itens);
        $this->assertSame($this->fabio->id, $mercadoA->pago_por_id);

        // produto que só aparece nas Entradas é criado; categoria de carro vira Produtos Veiculares
        $this->assertSame('Limpeza', $this->produto('Detergente')->categoria->nome);
        $this->assertSame('Produtos Veiculares', $this->produto('Óleo de Motor')->categoria->nome);

        // Ponderado fica congelado com as partes calculadas pela planilha
        $ponderado = ItemCompra::whereNotNull('divisao_congelada')->sole();
        $this->assertEquals([$this->fabio->id => 7, $this->joice->id => 3], $ponderado->divisao_congelada);

        // Joice deve 15 (arroz) + 6 (detergente); Fabio deve 7 (ponderado)
        $saldo = app(SaldoService::class)->calcular($this->fabio, $this->joice);
        $this->assertEqualsWithDelta(14, $saldo['saldo'], 0.001);
    }

    public function test_duplicado_exato_e_quase_duplicado()
    {
        $this->importar(
            ['Entradas' => [
                $this->entradaCasa('2026-04-01', 'Pão', 'Padaria', 'Alimentação', 1, 1, 8, 'Fabio', 'Repartido'),
                $this->entradaCasa('2026-04-01', 'Serviço de Internet', 'GGNet', 'Contas', 1, 1, 119.9, 'Fabio', 'Repartido'),
            ]],
            ['Entradas' => [
                $this->entradaPessoal('2026-04-01', 'Pão', 'Padaria', 'Alimentação', 1, 1, 8),
                $this->entradaPessoal('2026-04-01', 'Serviço de Internet', 'GGNet', 'Contas', 1, 1, 125),
                $this->entradaPessoal('2026-04-02', 'Café', 'Padaria', 'Alimentação', 1, 1, 5),
            ]],
        );

        // o Pão pessoal some (vale o da casa); a Internet pessoal vira pendência; o Café entra
        $this->assertSame(['Café', 'Pão', 'Serviço de Internet'],
            ItemCompra::with('produto')->get()->pluck('produto.nome')->sort()->values()->all());

        $pendencia = Pendencia::sole();
        $this->assertSame('quase_duplicado', $pendencia->tipo);
        $this->assertSame($this->fabio->id, $pendencia->dono_id);
        $this->assertSame(125.0, (float) $pendencia->dados['pessoal']['total']);

        $cafe = Compra::whereHas('itens.produto', fn ($q) => $q->where('nome', 'Café'))->with('itens')->sole();
        $this->assertTrue($cafe->ehPessoal());
    }

    public function test_controle_financeiro_e_negativos_da_pessoal()
    {
        $cf = 'Controle Financeiro';
        $this->importar(
            ['Entradas' => [
                $this->entradaCasa('2026-05-01', 'Acerto', '', $cf, 1, 1, 100, 'Joice', 'Fabio'),
                $this->entradaCasa('2026-05-02', 'Devolução', 'Loja X', $cf, 1, 1, -50, 'Fabio', 'Repartido'),
                $this->entradaCasa('2026-05-03', 'Mesada', 'Tia', $cf, 1, 1, 30, 'Fabio', 'Repartido'),
                $this->entradaCasa('2026-05-10', 'Acerto do Cartão', 'Cartão', $cf, 1, 1, 96.03, 'Fabio', 'Joice'),
                $this->entradaCasa('2026-06-10', 'Acerto do Cartão', 'Cartão', $cf, 1, 1, 96.03, 'Fabio', 'Joice'),
            ]],
            ['Entradas' => [
                $this->entradaPessoal('2026-05-01', 'Acerto', '', $cf, 1, 1, -100),          // espelho do acerto da casa
                $this->entradaPessoal('2026-05-04', 'Retirada de Investimento', 'Banco', $cf, 1, 1, -500),
                $this->entradaPessoal('2026-05-05', 'Acerto', 'Vizinha', 'Contas', 1, 1, -30),
                $this->entradaPessoal('2026-05-05', 'Acerto', 'Vizinha', 'Contas', 1, 1, -30), // repetido
            ]],
        );

        $t = Transferencia::sole();
        $this->assertSame([$this->joice->id, $this->fabio->id, 100.0], [$t->de_id, $t->para_id, (float) $t->valor]);

        $reembolsos = Reembolso::orderBy('data')->get();
        $this->assertCount(2, $reembolsos);
        $this->assertSame(['Loja X', null, 50.0], [$reembolsos[0]->de_quem, $reembolsos[0]->dono_id, (float) $reembolsos[0]->valor]);
        $this->assertSame(['Vizinha', $this->fabio->id, 30.0], [$reembolsos[1]->de_quem, $reembolsos[1]->dono_id, (float) $reembolsos[1]->valor]);

        // Acerto do Cartão: uma compra parcelada, uma parcela por linha
        $cartao = Compra::whereNotNull('parcelas_total')->with('parcelas', 'itens.produto')->sole();
        $this->assertSame(2, $cartao->parcelas_total);
        $this->assertEqualsWithDelta(192.06, (float) $cartao->valor_total_parcelado, 0.001);
        $this->assertSame('Compra no cartão (Joice)', $cartao->itens->sole()->produto->nome);
        $this->assertSame($this->joice->id, $cartao->itens->sole()->dono_id);

        // outro lançamento do Controle Financeiro vira "Repasse"
        $this->assertSame(1, ItemCompra::whereHas('produto', fn ($q) => $q->where('nome', 'Repasse'))->count());

        $this->assertSame('quase_duplicado', Pendencia::sole()->tipo);
    }

    public function test_parcelamentos()
    {
        $this->importar(
            ['Entradas' => [
                $this->entradaCasa('2026-01-15', 'Geladeira', 'Loja Y', 'Eletrodomésticos', 1, 1, 3000, 'Fabio', 'Repartido'),
            ]],
            [
                'Entradas' => [
                    $this->entradaPessoal('2026-01-15', 'Geladeira', 'Loja Y', 'Eletrodomésticos', 1, 1, 1050),
                    $this->entradaPessoal('2026-02-15', 'Geladeira', 'Loja Y', 'Eletrodomésticos', 1, 1, 1050),
                    $this->entradaPessoal('2026-03-15', 'Geladeira', 'Loja Y', 'Eletrodomésticos', 1, 1, 1050),
                    $this->entradaPessoal('2026-02-20', 'Fone', 'Loja Z', 'Eletrônicos', 1, 1, 50),
                    $this->entradaPessoal('2026-03-20', 'Fone', 'Loja Z', 'Eletrônicos', 1, 1, 50),
                ],
                'Parcelado' => [
                    $this->parcelado('2026-01-15', 'Geladeira', 'Loja Y', 3, 1050),  // compra inteira na casa
                    $this->parcelado('2026-02-20', 'Fone', 'Loja Z', 2, 50),         // só parcelas mês a mês
                    $this->parcelado('2025-06-01', 'Antigo', 'Loja', 4, 10),        // antes da pessoal: ignorado
                    $this->parcelado('2026-06-01', 'Sumido', 'Loja W', 3, 20),      // sem linhas: pendência
                    $this->parcelado('2026-02-01', 'Spotify', 'Spotify', 0, 21.9),  // 0 parcelas: assinatura
                    $this->parcelado(null, 'Abacate', 'Shopee', 2, 5),              // sem data: pendência
                ],
            ],
        );

        $this->assertSame(2, Compra::count());

        // Geladeira: fica a compra da casa com o parcelamento; a diferença vira juros
        $geladeira = Compra::whereHas('local', fn ($q) => $q->where('nome', 'Loja Y'))->with('itens', 'parcelas')->sole();
        $this->assertSame(3, $geladeira->parcelas_total);
        $this->assertEqualsWithDelta(3150, (float) $geladeira->valor_total_parcelado, 0.001);
        $this->assertEqualsWithDelta(150, (float) $geladeira->itens->sole()->juros, 0.001);
        $this->assertNull($geladeira->itens->sole()->dono_id); // divisão da casa
        $this->assertSame(['2026-01-15', '2026-02-15', '2026-03-15'], $geladeira->parcelas->map(fn ($p) => $p->vencimento->toDateString())->all());

        // Fone: as linhas mensais viram uma compra parcelada
        $fone = Compra::whereHas('local', fn ($q) => $q->where('nome', 'Loja Z'))->with('itens', 'parcelas')->sole();
        $this->assertSame('2026-02-20', $fone->data->toDateString());
        $this->assertSame(2, $fone->parcelas_total);
        $this->assertEqualsWithDelta(100, (float) $fone->itens->sole()->preco_total, 0.001);
        $this->assertSame($this->fabio->id, $fone->itens->sole()->dono_id);

        $this->assertSame(1, Assinatura::count());
        $this->assertEqualsWithDelta(21.9, (float) Assinatura::sole()->valor, 0.001);

        $pendencias = Pendencia::orderBy('id')->get();
        $this->assertSame(['parcelado_sem_compra', 'parcelado_sem_compra'], $pendencias->pluck('tipo')->all());
        $this->assertStringContainsString('Sumido', $pendencias->pluck('mensagem')->implode(' '));
        $this->assertStringContainsString('Abacate', $pendencias->pluck('mensagem')->implode(' '));
        $this->assertStringNotContainsString('Antigo', $pendencias->pluck('mensagem')->implode(' '));
    }

    public function test_conflitos_do_catalogo_lista_e_linha_incompleta()
    {
        $this->importar(
            [
                'Itens' => [
                    $this->item('Broa', 'Alimentação', 'kg'),
                    $this->item('Broa', 'Alimentação', 'unid'),
                    $this->item('Areia', 'Manutenção Doméstica', 'kg'),
                ],
                'Entradas' => [
                    $this->entradaCasa('2025-01-01', 'Água de Coco', '', 'Alimentação', 1, 1, 0, 'Ninguém', ''),
                    $this->entradaCasa('2026-01-02', 'Broa', 'Padaria', 'Alimentação', 0.5, 1, 9, 'Joice', 'Repartido', 'kg'),
                ],
                'Lista de Compras' => [['A' => 'Broa']],
            ],
            ['Itens' => [$this->item('Areia', 'Jardim e Horta', 'kg')]],
        );

        $conflitos = Pendencia::where('tipo', 'produto_conflitante')->orderBy('id')->pluck('mensagem')->all();
        $this->assertSame([
            'Produto "Broa" aparece duas vezes na planilha da casa: na linha 2 como Alimentação/kg e na linha 3 como Alimentação/unid. Ficou o primeiro.',
            'Produto "Areia" está como Manutenção Doméstica/kg na planilha da casa e como Jardim e Horta/kg na planilha pessoal. Ficou o primeiro.',
        ], $conflitos);
        $this->assertNull(Pendencia::where('tipo', 'produto_conflitante')->first()->dono_id); // catálogo é compartilhado

        $broa = $this->produto('Broa');
        $this->assertSame('kg', $broa->unidade);
        $this->assertTrue($broa->acompanhado);
        $this->assertFalse($this->produto('Areia')->acompanhado);

        $incompleta = Pendencia::where('tipo', 'linha_incompleta')->sole();
        $this->assertStringContainsString('Água de Coco', $incompleta->mensagem);
        $this->assertSame(1, Compra::count());
    }
}
