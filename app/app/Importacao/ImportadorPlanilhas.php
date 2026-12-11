<?php

namespace App\Importacao;

use App\Models\Assinatura;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\ItemCompra;
use App\Models\Local;
use App\Models\Pendencia;
use App\Models\Produto;
use App\Models\Reembolso;
use App\Models\Transferencia;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Importa as planilhas da casa e pessoal (regras em DESIGN.md, seção 9).
 *
 * Não abre nem fecha transação: quem chama decide (simulação = rollback).
 */
class ImportadorPlanilhas
{
    private const MAPA_CATEGORIAS = [
        'Produtos para o Carro' => 'Produtos Veiculares',
        'Produtos para a Motocleta' => 'Produtos Veiculares',
        'Produtos para a Motocicleta' => 'Produtos Veiculares',
    ];

    /** Categorias cujos produtos não entram na lista de compras (contas e serviços). */
    private const FORA_DA_LISTA = ['Contas', 'Transporte', 'Manutenção Veicular', 'Entretenimento'];

    private const UNIDADES = ['unid', 'kg', 'l', 'm', 'kWh', 'm²'];

    private const DIVISOES = ['Repartido', 'Joice', 'Fabio', 'Ponderado'];

    private User $fabio;

    private User $joice;

    /** @var array<string, int> nome => id */
    private array $categorias = [];

    /** @var array<string, array{id: int, nome: string, categoria: string, unidade: string}> chave => produto */
    private array $produtos = [];

    /** @var array<string, int> chave => id */
    private array $locais = [];

    /** @var array<string, int> */
    private array $contagem = [];

    /** @var array<string, mixed> valores da aba Balanço */
    public array $balanco = [];

    /** @var list<array<string, mixed>> parcelas de compras da casa que a planilha da casa esqueceu (Q62) */
    public array $lacunas = [];

    public function __construct(private string $arquivoCasa, private string $arquivoPessoal) {}

    /** @return array<string, int> contadores do que foi feito */
    public function executar(): array
    {
        $this->fabio = User::where('name', 'Fabio')->firstOrFail();
        $this->joice = User::where('name', 'Joice')->firstOrFail();

        $casa = LeitorPlanilha::ler($this->arquivoCasa, ['Entradas', 'Itens', 'Lista de Compras', 'Balanço']);
        $pessoal = LeitorPlanilha::ler($this->arquivoPessoal, ['Entradas', 'Itens', 'Parcelado', 'Lista de Compras']);

        $b = $casa['Balanço'][2] ?? [];
        $this->balanco = ['joice_deve' => (float) ($b['C'] ?? 0), 'fabio_deve' => (float) ($b['D'] ?? 0), 'saldo' => (float) ($b['E'] ?? 0)];

        // 1. Catálogo de produtos (casa primeiro: em conflito, vale a casa e gera pendência).
        $this->importarItens($casa['Itens'], 'casa');
        $this->importarItens($pessoal['Itens'], 'pessoal');

        // 2. Linhas das Entradas.
        $linhasCasa = $this->linhasEntradas($casa['Entradas'], 'casa');
        $linhasPessoal = $this->linhasEntradas($pessoal['Entradas'], 'pessoal');

        // 3. Linhas incompletas viram pendência e ficam de fora.
        $linhasCasa = array_values(array_filter($linhasCasa, fn ($l) => $this->validarLinhaCasa($l)));
        $linhasPessoal = array_values(array_filter($linhasPessoal, fn ($l) => $this->validarLinhaPessoal($l)));

        // 4. Duplicados exatos (data + produto + total): entra só a versão da casa.
        $indice = [];
        foreach ($linhasPessoal as $i => $l) {
            $indice[$this->chaveDuplicado($l)][] = $i;
        }
        $removerPessoal = [];
        foreach ($linhasCasa as $j => $l) {
            $k = $this->chaveDuplicado($l);
            if (! empty($indice[$k])) {
                $removerPessoal[array_shift($indice[$k])] = true;
                $linhasCasa[$j]['casou'] = true;
                $this->contar('duplicados_exatos');
            }
        }

        // 5. Quase-duplicados: item da casa pago pelo Fabio sem par exato, com item pessoal parecido
        //    no mesmo dia. Entra a versão da casa; a pessoal fica numa pendência para revisão.
        foreach ($linhasCasa as $l) {
            if (! empty($l['casou']) || $l['pagou'] !== 'Fabio') {
                continue;
            }
            foreach ($linhasPessoal as $i => $p) {
                if (isset($removerPessoal[$i]) || ! $this->parecidos($l, $p)) {
                    continue;
                }
                $removerPessoal[$i] = true;
                $this->pendencia('quase_duplicado', "pessoal:Entradas!{$p['linha']}",
                    "Item pessoal \"{$p['produto']}\" (R$ ".$this->brl($p['total']).") parece o item da casa \"{$l['produto']}\" (R$ ".$this->brl($l['total']).') do mesmo dia. Entrou só o da casa; importe o pessoal se forem itens diferentes.',
                    ['casa' => $this->resumo($l), 'pessoal' => $this->resumo($p)]);
                break;
            }
        }
        $linhasPessoal = array_values(array_diff_key($linhasPessoal, $removerPessoal));

        // 5b. Negativos da pessoal (Q65, Q67).
        $linhasPessoal = $this->tratarNegativosPessoal($linhasPessoal, $linhasCasa);

        // 6. "Controle Financeiro" da casa: transferências, reembolsos, Acerto do Cartão e repasses.
        $cartao = [];
        $linhasCompra = [];
        foreach ($linhasCasa as $l) {
            if ($l['tipo'] !== 'Controle Financeiro') {
                $linhasCompra[] = $l;

                continue;
            }
            $chaveProduto = $this->chave($l['produto']);
            if ($l['total'] < 0) {
                $this->criarReembolso($l);
            } elseif ($chaveProduto === 'acerto do cartao') {
                $cartao[] = $l;
            } elseif (in_array($chaveProduto, ['acerto', 'transferencia pix'], true)
                && in_array($this->chave($l['local']), ['', 'controle financeiro da casa', 'joice', 'fabio'], true)) {
                $this->criarTransferencia($l);
            } else {
                $l['produto'] = 'Repasse';
                $l['tipo'] = 'Outros';
                $linhasCompra[] = $l;
                $this->contar('repasses');
            }
        }
        if ($cartao) {
            $this->criarCompraCartao($cartao);
        }

        $linhasCompra = array_merge($linhasCompra, $linhasPessoal);

        // 7. Parcelado: junta as parcelas lançadas mês a mês numa compra parcelada (Q61–Q63, Q66);
        //    "Total de Parc. = 0" vira assinatura.
        $inicioPessoal = CarbonImmutable::parse(min(array_map(fn ($l) => $l['data']->toDateString(), $linhasPessoal ?: $linhasCompra)));
        $linhasCompra = $this->aplicarParcelado($pessoal['Parcelado'], $linhasCompra, $inicioPessoal);

        // 8. Agrupa as linhas em compras: mesma data + local + quem pagou (+ mesmo parcelamento).
        $grupos = [];
        foreach ($linhasCompra as $l) {
            $k = $l['data']->toDateString().'|'.$this->chave($l['local']).'|'.$l['pagou'].'|'.($l['parcelas'] ?? 0);
            $grupos[$k][] = $l;
        }
        foreach ($grupos as $linhas) {
            $this->criarCompra($linhas);
        }

        // 9. Produtos acompanhados (abas "Lista de Compras").
        $this->marcarAcompanhados($casa['Lista de Compras']);
        $this->marcarAcompanhados($pessoal['Lista de Compras']);

        return $this->contagem;
    }

    // ---------------------------------------------------------------- catálogo

    /** @param array<int, array<string, mixed>> $linhas */
    private function importarItens(array $linhas, string $fonte): void
    {
        foreach ($linhas as $n => $r) {
            $nome = trim((string) ($r['B'] ?? ''));
            if ($n === 1 || $nome === '' || trim((string) ($r['C'] ?? '')) === 'Controle Financeiro') {
                continue;
            }
            $categoria = $this->nomeCategoria((string) ($r['C'] ?? ''));
            $unidade = $this->unidade((string) ($r['D'] ?? ''));
            $existente = $this->produtos[$this->chave($nome)] ?? null;

            if ($existente === null) {
                $this->criarProduto($nome, $categoria, $unidade, "{$fonte}:Itens!{$n}");
            } elseif ($existente['categoria'] !== $categoria || $existente['unidade'] !== $unidade) {
                $this->pendencia('produto_conflitante', "{$fonte}:Itens!{$n}",
                    $this->mensagemConflito($existente, "{$fonte}:Itens!{$n}", "{$categoria}/{$unidade}"),
                    ['produto_id' => $existente['id'], 'alternativa' => ['categoria' => $categoria, 'unidade' => $unidade]]);
            }
        }
    }

    /** Texto do conflito, dizendo em que planilha e linha está cada versão. */
    private function mensagemConflito(array $existente, string $origem, string $outra): string
    {
        $planilha = fn (?string $o) => str_starts_with((string) $o, 'casa:') ? 'na planilha da casa' : 'na planilha pessoal';
        $linha = fn (?string $o) => substr((string) $o, strrpos((string) $o, '!') + 1);
        $primeira = "{$existente['categoria']}/{$existente['unidade']}";

        if ($planilha($existente['origem'] ?? null) === $planilha($origem)) {
            return "Produto \"{$existente['nome']}\" aparece duas vezes {$planilha($origem)}: na linha {$linha($existente['origem'] ?? null)} como {$primeira} e na linha {$linha($origem)} como {$outra}. Ficou o primeiro.";
        }

        return "Produto \"{$existente['nome']}\" está como {$primeira} {$planilha($existente['origem'] ?? null)} e como {$outra} {$planilha($origem)}. Ficou o primeiro.";
    }

    private function criarProduto(string $nome, string $categoria, string $unidade, ?string $origem = null): array
    {
        $produto = Produto::create([
            'nome' => $nome,
            'categoria_id' => $this->categoria($categoria),
            'unidade' => $unidade,
            'entra_na_lista' => ! in_array($categoria, self::FORA_DA_LISTA, true),
        ]);
        $this->contar('produtos');

        return $this->produtos[$this->chave($nome)] = ['id' => $produto->id, 'nome' => $nome, 'categoria' => $categoria, 'unidade' => $unidade, 'origem' => $origem];
    }

    /** Produto pela chave; se não existir no catálogo, cria com os dados da linha. */
    private function produto(string $nome, string $tipo, string $unidade): int
    {
        $p = $this->produtos[$this->chave($nome)] ?? $this->criarProduto($nome, $this->nomeCategoria($tipo), $this->unidade($unidade));

        return $p['id'];
    }

    private function categoria(string $nome): int
    {
        return $this->categorias[$nome] ??= Categoria::create(['nome' => $nome])->id;
    }

    private function nomeCategoria(string $nome): string
    {
        $nome = trim($nome);
        if ($nome === '' || str_starts_with($nome, '#')) {
            return 'Outros';
        }

        return self::MAPA_CATEGORIAS[$nome] ?? $nome;
    }

    private function unidade(string $u): string
    {
        $u = trim($u);

        return in_array($u, self::UNIDADES, true) ? $u : 'unid';
    }

    private function local(string $nome): ?int
    {
        $nome = trim($nome);
        if ($nome === '') {
            return null;
        }

        return $this->locais[$this->chave($nome)] ??= Local::create(['nome' => $nome])->id;
    }

    // ---------------------------------------------------------------- linhas

    /**
     * @param  array<int, array<string, mixed>>  $linhas
     * @return list<array<string, mixed>>
     */
    private function linhasEntradas(array $linhas, string $fonte): array
    {
        $casa = $fonte === 'casa';
        $saida = [];

        foreach ($linhas as $n => $r) {
            $produto = trim((string) ($r['B'] ?? ''));
            if ($n === 1 || $produto === '') {
                continue;
            }
            $num = $this->num($r['F'] ?? null);
            $num = $num > 0 ? $num : 1.0;
            $preco = $this->num($r['G'] ?? null);
            if ($preco == 0.0 && $this->num($r['I'] ?? null) != 0.0) {
                $preco = $this->num($r['I']) / $num;
            }

            $saida[] = [
                'fonte' => $fonte,
                'linha' => $n,
                'data' => $this->data($r['A'] ?? null),
                'produto' => $produto,
                'local' => trim((string) ($r['C'] ?? '')),
                'tipo' => trim((string) ($r['D'] ?? '')),
                'quant' => $this->num($r['E'] ?? null),
                'num' => $num,
                'preco' => round($preco, 2),
                'total' => round(round($preco, 2) * $num, 2),
                'unid' => trim((string) ($r[$casa ? 'O' : 'M'] ?? '')),
                'pagou' => $casa ? trim((string) ($r['J'] ?? '')) : 'Fabio',
                'divisao' => $casa ? trim((string) ($r['K'] ?? '')) : 'Fabio',
                'valor_joice' => $casa ? $this->num($r['P'] ?? null) : 0.0,
                'valor_fabio' => $casa ? $this->num($r['Q'] ?? null) : 0.0,
            ];
        }

        return $saida;
    }

    private function validarLinhaCasa(array $l): bool
    {
        $problema = match (true) {
            $l['data'] === null => 'sem data válida',
            ! in_array($l['pagou'], ['Fabio', 'Joice'], true) => 'sem quem pagou'.($l['pagou'] !== '' ? " (\"{$l['pagou']}\")" : ''),
            ! in_array($l['divisao'], self::DIVISOES, true) => 'sem divisão',
            default => null,
        };

        return $this->registrarIncompleta($l, $problema);
    }

    private function validarLinhaPessoal(array $l): bool
    {
        return $this->registrarIncompleta($l, $l['data'] === null ? 'sem data válida' : null);
    }

    private function registrarIncompleta(array $l, ?string $problema): bool
    {
        if ($problema === null) {
            return true;
        }
        $this->pendencia('linha_incompleta', "{$l['fonte']}:Entradas!{$l['linha']}",
            "Linha \"{$l['produto']}\" (R$ ".$this->brl($l['total']).") {$problema}. Não foi importada.", $this->resumo($l));

        return false;
    }

    private function chaveDuplicado(array $l): string
    {
        return $l['data']->toDateString().'|'.$this->chave($l['produto']).'|'.number_format($l['total'], 2, '.', '');
    }

    /** Mesmo dia e (mesmo produto com valor até 10% diferente, ou mesmo valor com nome parecido). */
    private function parecidos(array $casa, array $pessoal): bool
    {
        if (! $casa['data']->equalTo($pessoal['data'])) {
            return false;
        }
        $diferenca = abs($casa['total'] - $pessoal['total']);
        $a = $this->chave($casa['produto']);
        $b = $this->chave($pessoal['produto']);

        if ($a === $b) {
            return $diferenca <= max(0.10 * abs($casa['total']), 0.05);
        }
        similar_text($a, $b, $percentual);

        return $diferenca <= 0.01 && ($percentual >= 60 || str_contains($a, $b) || str_contains($b, $a));
    }

    // ---------------------------------------------------------------- criação

    private function usuario(string $nome): ?User
    {
        return match ($nome) {
            'Fabio' => $this->fabio,
            'Joice' => $this->joice,
            default => null,
        };
    }

    private function criarTransferencia(array $l): void
    {
        $de = $this->usuario($l['pagou']);
        $para = $this->usuario($l['divisao']);
        if ($para === null || $para->is($de)) {
            $this->pendencia('linha_incompleta', "casa:Entradas!{$l['linha']}",
                "Acerto \"{$l['produto']}\" com divisão \"{$l['divisao']}\" não é uma transferência entre vocês. Não foi importado.", $this->resumo($l));

            return;
        }
        Transferencia::create(['data' => $l['data'], 'de_id' => $de->id, 'para_id' => $para->id, 'valor' => $l['total'], 'observacao' => $l['produto']]);
        $this->contar('transferencias');
    }

    private function criarReembolso(array $l): void
    {
        Reembolso::create([
            'data' => $l['data'],
            'de_quem' => $l['local'] !== '' ? $l['local'] : $l['produto'],
            'recebido_por_id' => $this->usuario($l['pagou'])->id,
            'dono_id' => $l['divisao'] === 'Repartido' ? null : $this->usuario($l['divisao'])?->id,
            'valor' => abs($l['total']),
            'observacao' => $l['produto'],
        ]);
        $this->contar('reembolsos');
    }

    /** "Acerto do Cartão": uma compra parcelada, cada linha da planilha é uma parcela. */
    private function criarCompraCartao(array $linhas): void
    {
        usort($linhas, fn ($a, $b) => $a['data'] <=> $b['data']);
        $primeira = $linhas[0];
        $total = round(array_sum(array_column($linhas, 'total')), 2);
        $dono = $this->usuario($primeira['divisao']);

        $compra = Compra::create([
            'data' => $primeira['data'],
            'local_id' => $this->local($primeira['local']),
            'pago_por_id' => $this->usuario($primeira['pagou'])->id,
            'dono_padrao_id' => $dono?->id,
            'parcelas_total' => count($linhas),
            'valor_total_parcelado' => $total,
            'origem' => 'importacao',
        ]);
        $compra->itens()->create([
            'produto_id' => $this->produto('Compra no cartão (Joice)', 'Outros', 'unid'),
            'quant_embalagem' => 1, 'num_embalagens' => 1, 'preco_embalagem' => $total,
            'dono_id' => $dono?->id,
        ]);
        foreach ($linhas as $i => $l) {
            $compra->parcelas()->create(['numero' => $i + 1, 'vencimento' => $l['data'], 'valor' => $l['total']]);
        }
        $this->contar('compras');
        $this->contar('itens');
        $this->contar('compras_parceladas');
    }

    /**
     * Negativos da pessoal: espelhos de transferências/acertos da casa são descartados (Q65);
     * os demais viram reembolsos pessoais do Fabio, exceto a retirada de investimento (Q67).
     *
     * @param  list<array<string, mixed>>  $pessoal
     * @param  list<array<string, mixed>>  $casa
     * @return list<array<string, mixed>> linhas pessoais restantes
     */
    private function tratarNegativosPessoal(array $pessoal, array $casa): array
    {
        $espelhos = [];
        $reembolsosVistos = [];
        foreach ($casa as $l) {
            if ($l['tipo'] !== 'Controle Financeiro') {
                continue;
            }
            $k = $l['data']->toDateString().'|'.number_format($l['total'], 2, '.', '');
            $espelhos[$k] = ($espelhos[$k] ?? 0) + 1;
            if ($l['total'] < 0) {
                $reembolsosVistos[$l['data']->toDateString().'|'.$this->chave($l['local']).'|'.number_format($l['total'], 2, '.', '')] = true;
            }
        }

        $restantes = [];
        foreach ($pessoal as $p) {
            if ($p['total'] >= 0) {
                $restantes[] = $p;

                continue;
            }
            $kEspelho = $p['data']->toDateString().'|'.number_format(-$p['total'], 2, '.', '');
            if (! empty($espelhos[$kEspelho])) {
                $espelhos[$kEspelho]--;
                $this->contar('negativos_espelho_descartados');

                continue;
            }
            if ($this->chave($p['produto']) === 'retirada de investimento') {
                $this->contar('retirada_de_investimento_ignorada');

                continue;
            }
            $kReembolso = $p['data']->toDateString().'|'.$this->chave($p['local']).'|'.number_format($p['total'], 2, '.', '');
            if (isset($reembolsosVistos[$kReembolso])) {
                $this->pendencia('quase_duplicado', "pessoal:Entradas!{$p['linha']}",
                    "Reembolso de \"{$p['local']}\" (R$ ".$this->brl(abs($p['total'])).') repetido no mesmo dia. Entrou só um; importe este se foram dois reembolsos.',
                    $this->resumo($p));

                continue;
            }
            $reembolsosVistos[$kReembolso] = true;
            Reembolso::create([
                'data' => $p['data'],
                'de_quem' => $p['local'] !== '' ? $p['local'] : $p['produto'],
                'recebido_por_id' => $this->fabio->id,
                'dono_id' => $this->fabio->id,
                'valor' => abs($p['total']),
                'observacao' => $p['produto'],
            ]);
            $this->contar('reembolsos_pessoais');
        }

        return $restantes;
    }

    /**
     * Parcelamentos (aba Parcelado da pessoal):
     * - compra inteira na casa + parcelas mês a mês na pessoal → fica a da casa, com o parcelamento (Q63);
     * - parcelas lançadas mês a mês → uma compra parcelada; vale a divisão da casa se ela tiver as linhas (Q61, Q62);
     * - sem linhas: antes do início da Entradas pessoal é ignorado, depois vira pendência (Q66).
     *
     * @param  array<int, array<string, mixed>>  $parcelado
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array<string, mixed>> linhas com os parcelamentos já juntados
     */
    private function aplicarParcelado(array $parcelado, array $linhas, CarbonImmutable $inicio): array
    {
        $porProduto = [];
        foreach ($linhas as $i => $l) {
            $porProduto[$this->chave($l['produto'])][] = $i;
        }
        $consumidas = [];
        $novas = [];
        $hoje = CarbonImmutable::today();

        foreach ($parcelado as $n => $r) {
            $produto = trim((string) ($r['B'] ?? ''));
            if ($n === 1 || $produto === '') {
                continue;
            }
            $data = $this->data($r['A'] ?? null);
            $qtd = (int) $this->num($r['G'] ?? null);
            $valorParcela = round($this->num($r['I'] ?? null), 2);
            $origem = "pessoal:Parcelado!{$n}";

            if ($data === null) {
                $this->pendencia('parcelado_sem_compra', $origem, "Parcelamento \"{$produto}\" sem data válida. Não foi importado.", ['linha' => $r]);

                continue;
            }
            if ($qtd === 0) {
                $this->criarAssinatura($r, $data, $linhas);

                continue;
            }
            if ($valorParcela <= 0) {
                $this->contar('parcelamentos_sem_valor_ou_negativos_ignorados');

                continue;
            }

            $total = round($qtd * $valorParcela, 2);
            $tolerancia = max(0.02, 0.01 * $valorParcela);
            $candidatos = array_values(array_filter($porProduto[$this->chave($produto)] ?? [], fn ($i) => ! isset($consumidas[$i])));

            $inteira = null;
            foreach ($candidatos as $i) {
                $l = $linhas[$i];
                if ($qtd > 1 && $l['fonte'] === 'casa' && $l['data']->equalTo($data) && abs($l['total'] - $valorParcela) > $tolerancia) {
                    $inteira = $i;
                    break;
                }
            }

            $porMes = []; // mês (0..qtd-1) => índices das linhas com o valor da parcela
            foreach ($candidatos as $i) {
                $l = $linhas[$i];
                if ($i === $inteira || abs($l['total'] - $valorParcela) > $tolerancia) {
                    continue;
                }
                $mes = ($l['data']->year - $data->year) * 12 + $l['data']->month - $data->month;
                if ($mes >= 0 && $mes < $qtd && ! isset($porMes[$mes][$l['fonte']])) {
                    $porMes[$mes][$l['fonte']] = $i;
                }
            }

            if ($inteira !== null) {
                $consumidas[$inteira] = true;
                foreach ($porMes as $fontes) {
                    if (isset($fontes['pessoal'])) {
                        $consumidas[$fontes['pessoal']] = true;
                    }
                }
                $novas[] = $linhas[$inteira] + ['parcelas' => $qtd, 'total_parcelado' => $total];
                $this->contar('parcelamentos_compra_inteira_na_casa');

                continue;
            }

            if ($porMes) {
                $mesesCasa = [];
                $base = null;
                foreach ($porMes as $mes => $fontes) {
                    foreach ($fontes as $fonte => $i) {
                        $consumidas[$i] = true;
                    }
                    if (isset($fontes['casa'])) {
                        $mesesCasa[] = $mes;
                        $base ??= $linhas[$fontes['casa']];
                    }
                }
                $base ??= $linhas[reset($porMes)[array_key_first(reset($porMes))]];

                $quant = $this->num($r['D'] ?? null);
                $num = $this->num($r['F'] ?? null);
                $num = $num > 0 ? $num : 1.0;
                $preco = round($total / $num, 2);
                $novas[] = array_merge($base, [
                    'data' => $data,
                    'produto' => $produto,
                    'local' => trim((string) ($r['C'] ?? '')) ?: $base['local'],
                    'quant' => $quant > 0 ? $quant : 1.0,
                    'num' => $num,
                    'preco' => $preco,
                    'total' => round($preco * $num, 2),
                    'parcelas' => $qtd,
                    'total_parcelado' => $total,
                ]);
                $this->contar('parcelamentos_mes_a_mes_juntados');

                if ($mesesCasa) {
                    for ($mes = 0; $mes < $qtd; $mes++) {
                        $vencimento = $data->addMonthsNoOverflow($mes);
                        if ($vencimento->lte($hoje) && ! in_array($mes, $mesesCasa, true)) {
                            $this->lacunas[] = ['produto' => $produto, 'vencimento' => $vencimento, 'valor' => $valorParcela, 'pagou' => $base['pagou'], 'divisao' => $base['divisao']];
                        }
                    }
                }

                continue;
            }

            if ($data->lt($inicio)) {
                $this->contar('parcelamentos_anteriores_a_entradas_ignorados');

                continue;
            }
            $this->pendencia('parcelado_sem_compra', $origem,
                "Parcelamento \"{$produto}\" de {$data->format('d/m/Y')} ({$qtd}× R$ ".$this->brl($valorParcela).') não tem as parcelas correspondentes nas Entradas. Não foi importado.',
                ['data' => $data->toDateString(), 'produto' => $produto, 'local' => $r['C'] ?? null, 'parcelas' => $qtd, 'valor_parcela' => $valorParcela]);
        }

        return array_merge(array_values(array_diff_key($linhas, $consumidas)), $novas);
    }

    private function criarAssinatura(array $r, CarbonImmutable $data, array $linhas): void
    {
        $produto = trim((string) $r['B']);
        $local = trim((string) ($r['C'] ?? ''));
        $ultimo = null;
        foreach ($linhas as $l) {
            if ($this->chave($l['produto']) === $this->chave($produto) && $this->chave($l['local']) === $this->chave($local)
                && ($ultimo === null || $l['data']->gt($ultimo))) {
                $ultimo = $l['data'];
            }
        }

        Assinatura::create([
            'produto_id' => $this->produto($produto, 'Contas', (string) ($r['E'] ?? 'unid')),
            'local_id' => $this->local($local),
            'pago_por_id' => $this->fabio->id,
            'dono_id' => $this->fabio->id,
            'valor' => round($this->num($r['I'] ?? null), 2),
            'dia_mes' => $data->day,
            'inicio' => $data,
            'ultimo_lancamento' => $ultimo,
        ]);
        $this->contar('assinaturas');
    }

    /** @param list<array<string, mixed>> $linhas mesma data, local, pagador e parcelamento */
    private function criarCompra(array $linhas): void
    {
        $primeira = $linhas[0];
        $pagador = $this->usuario($primeira['pagou']);
        $parcelas = $primeira['parcelas'] ?? null;

        $itens = [];
        foreach ($linhas as $l) {
            $quant = $l['quant'] > 0 ? $l['quant'] : 1.0;
            if ($l['quant'] <= 0) {
                $this->contar('quantidade_ausente_assumida_1');
            }
            [$unitario, $total] = ItemCompra::derivados($quant, $l['num'], $l['preco']);
            $dono = $l['divisao'] === 'Repartido' || $l['divisao'] === 'Ponderado' ? null : $this->usuario($l['divisao'])?->id;

            $itens[] = [
                'produto_id' => $this->produto($l['produto'], $l['tipo'], $l['unid']),
                'quant_embalagem' => $quant,
                'num_embalagens' => $l['num'],
                'preco_embalagem' => $l['preco'],
                'preco_unitario' => $unitario,
                'preco_total' => $total,
                'desconto' => 0,
                'juros' => $parcelas ? round($l['total_parcelado'] - $total, 4) : 0,
                'dono_id' => $dono,
                'divisao_congelada' => $l['divisao'] === 'Ponderado' ? json_encode($this->divisaoCongelada($l, $total)) : null,
            ];
            if ($l['divisao'] === 'Ponderado') {
                $this->contar('itens_ponderados_congelados');
            }
        }

        $donos = array_count_values(array_map(fn ($i) => (string) $i['dono_id'], $itens));
        arsort($donos);
        $donoPadrao = array_key_first($donos);

        $compra = Compra::create([
            'data' => $primeira['data'],
            'local_id' => $this->local($primeira['local']),
            'pago_por_id' => $pagador->id,
            'dono_padrao_id' => $donoPadrao === '' ? null : (int) $donoPadrao,
            'parcelas_total' => $parcelas,
            'valor_total_parcelado' => $parcelas ? round(array_sum(array_column($linhas, 'total_parcelado')), 2) : null,
            'origem' => 'importacao',
        ]);

        $agora = now();
        DB::table('itens_compra')->insert(array_map(fn ($i) => $i + ['compra_id' => $compra->id, 'created_at' => $agora, 'updated_at' => $agora], $itens));
        $this->contar('compras');
        $this->contar('itens', count($itens));

        if ($parcelas) {
            $this->criarParcelas($compra, $parcelas, (float) $compra->valor_total_parcelado);
            $this->contar('compras_parceladas');
        }
    }

    /** Parcelas mensais a partir do mês da compra (como a aba "Hist. de Parcel."). */
    private function criarParcelas(Compra $compra, int $quantidade, float $total): void
    {
        $valor = round($total / $quantidade, 2);
        for ($i = 1; $i <= $quantidade; $i++) {
            $compra->parcelas()->create([
                'numero' => $i,
                'vencimento' => CarbonImmutable::parse($compra->data)->addMonthsNoOverflow($i - 1),
                'valor' => $i < $quantidade ? $valor : round($total - $valor * ($quantidade - 1), 2),
            ]);
        }
    }

    /** Partes de cada um num item "Ponderado", a partir do que a planilha calculou. */
    private function divisaoCongelada(array $l, float $total): array
    {
        if ($l['pagou'] === 'Fabio') {
            return [$this->joice->id => round($l['valor_joice'], 4), $this->fabio->id => round($total - $l['valor_joice'], 4)];
        }

        return [$this->fabio->id => round($l['valor_fabio'], 4), $this->joice->id => round($total - $l['valor_fabio'], 4)];
    }

    /** @param array<int, array<string, mixed>> $linhas */
    private function marcarAcompanhados(array $linhas): void
    {
        foreach ($linhas as $n => $r) {
            $nome = trim((string) ($r['A'] ?? ''));
            if ($n === 1 || $nome === '') {
                continue;
            }
            $produto = $this->produtos[$this->chave($nome)] ?? null;
            if ($produto === null) {
                $this->contar('lista_produto_inexistente');

                continue;
            }
            if (Produto::whereKey($produto['id'])->where('acompanhado', false)->update(['acompanhado' => true])) {
                $this->contar('produtos_acompanhados');
            }
        }
    }

    // ---------------------------------------------------------------- utilitários

    private function pendencia(string $tipo, string $origem, string $mensagem, array $dados = []): void
    {
        // O que veio da planilha pessoal só o Fabio vê (o catálogo de produtos é compartilhado).
        $dono = str_starts_with($origem, 'pessoal:') && $tipo !== 'produto_conflitante' ? $this->fabio->id : null;
        Pendencia::create(['tipo' => $tipo, 'origem' => $origem, 'mensagem' => $mensagem, 'dados' => $dados, 'dono_id' => $dono]);
        $this->contar("pendencias_{$tipo}");
    }

    private function contar(string $chave, int $quantidade = 1): void
    {
        $this->contagem[$chave] = ($this->contagem[$chave] ?? 0) + $quantidade;
    }

    /** Chave de comparação: minúsculas, sem acento, espaços normalizados. */
    private function chave(string $texto): string
    {
        return Str::of($texto)->ascii()->lower()->squish()->toString();
    }

    private function data(mixed $valor): ?CarbonImmutable
    {
        if (! is_numeric($valor) || (float) $valor < 36526) { // antes de 2000 = inválida
            return null;
        }

        return CarbonImmutable::create(1899, 12, 30)->addDays((int) $valor);
    }

    private function num(mixed $valor): float
    {
        if (is_numeric($valor)) {
            return (float) $valor;
        }
        if (is_string($valor) && is_numeric($v = str_replace(',', '.', trim($valor)))) {
            return (float) $v;
        }

        return 0.0;
    }

    private function brl(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }

    private function resumo(array $l): array
    {
        return [
            'origem' => "{$l['fonte']}:Entradas!{$l['linha']}",
            'data' => $l['data']?->toDateString(),
            'produto' => $l['produto'],
            'local' => $l['local'],
            'tipo' => $l['tipo'],
            'quant' => $l['quant'],
            'num' => $l['num'],
            'preco' => $l['preco'],
            'total' => $l['total'],
            'pagou' => $l['pagou'],
            'divisao' => $l['divisao'],
        ];
    }
}
