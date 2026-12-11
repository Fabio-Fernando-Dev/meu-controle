<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\ItemCompra;
use App\Models\Local;
use App\Models\Produto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Grava compras digitadas: itens, rateio de desconto e juros, parcelas e histórico
 * (ver DESIGN.md, 4. Itens e preços / Parcelamento e juros).
 */
class CompraService
{
    /**
     * @param  array<string, mixed>  $dados  dados validados por CompraRequest
     */
    public function salvar(array $dados, User $autor, ?Compra $compra = null): Compra
    {
        return DB::transaction(function () use ($dados, $autor, $compra) {
            $antes = $compra ? $this->retrato($compra) : null;
            $antigos = $compra ? $compra->itens->keyBy('id') : collect();

            $cabecalho = [
                'data' => $dados['data'],
                'local_id' => $this->local($dados),
                'pago_por_id' => $dados['pago_por_id'],
                'dono_padrao_id' => $this->dono($dados['divisao_padrao']),
                'parcelas_total' => $dados['parcelas_total'] ?? null,
                'valor_total_parcelado' => ($dados['parcelas_total'] ?? null) ? $dados['valor_total_parcelado'] : null,
                'observacao' => $dados['observacao'] ?? null,
            ];

            if ($compra) {
                $compra->update($cabecalho);
                $compra->itens()->delete();
                $compra->parcelas()->delete();
            } else {
                $compra = Compra::create($cabecalho + ['origem' => 'manual', 'status' => 'confirmada', 'criado_por_id' => $autor->id]);
            }

            $itens = $this->ratear($dados['itens'], (float) ($dados['desconto'] ?? 0), $cabecalho['valor_total_parcelado']);

            foreach ($itens as $item) {
                $congelada = null;
                if ($item['divisao'] === 'congelada') {
                    $congelada = $antigos->get($item['id'] ?? 0)?->divisao_congelada;
                }

                $compra->itens()->create([
                    'produto_id' => $item['produto_id'] ?? $this->novoProduto($item['novo_produto']),
                    'quant_embalagem' => $item['quant_embalagem'],
                    'num_embalagens' => $item['num_embalagens'],
                    'preco_embalagem' => $item['preco_embalagem'],
                    'desconto' => $item['desconto'],
                    'juros' => $item['juros'],
                    'dono_id' => $congelada ? null : $this->dono($item['divisao']),
                    'divisao_congelada' => $congelada,
                    'observacao' => $item['observacao'] ?? null,
                ]);
            }

            if ($compra->parcelas_total) {
                $this->criarParcelas($compra);
            }

            $compra->load('itens.produto', 'local', 'pagoPor');
            if ($antes === null) {
                // Compra nova: os produtos comprados saem da lista (editar não mexe na lista).
                app(ListaComprasService::class)->darBaixa($compra);
            }
            $depois = $this->retrato($compra);
            if (! $compra->ehPessoal() || ($antes && ! $antes['pessoal'])) {
                HistoricoService::registrar($compra, $antes ? 'alterou' : 'criou', $antes, $depois);
            }

            return $compra;
        });
    }

    public function excluir(Compra $compra): void
    {
        DB::transaction(function () use ($compra) {
            $retrato = $this->retrato($compra);
            if (! $retrato['pessoal']) {
                HistoricoService::registrar($compra, 'excluiu', $retrato, null);
            }
            $compra->itens()->delete();
            $compra->parcelas()->delete();
            $compra->delete();
        });
    }

    /**
     * Rateia o desconto da nota pelo valor dos itens e os juros (total parcelado − total à vista)
     * pelo valor já com desconto.
     *
     * @return list<array<string, mixed>>
     */
    public function ratear(array $itens, float $desconto, ?float $totalParcelado): array
    {
        $totais = array_map(fn ($i) => ItemCompra::derivados((float) $i['quant_embalagem'], (float) $i['num_embalagens'], (float) $i['preco_embalagem'])[1], $itens);
        $soma = array_sum($totais);
        $juros = $totalParcelado !== null ? $totalParcelado - ($soma - $desconto) : 0.0;
        $base = $soma - $desconto;

        foreach ($itens as $k => $item) {
            $parteDesconto = $soma > 0 ? $desconto * $totais[$k] / $soma : 0.0;
            $itens[$k]['desconto'] = round($parteDesconto, 4);
            $itens[$k]['juros'] = $base > 0 ? round($juros * ($totais[$k] - $parteDesconto) / $base, 4) : 0.0;
        }

        return array_values($itens);
    }

    /** Fotografia legível da compra para o histórico. */
    public function retrato(Compra $compra): array
    {
        $compra->loadMissing('itens.produto', 'local', 'pagoPor');
        $nomes = User::pluck('name', 'id');

        return [
            'data' => $compra->data->toDateString(),
            'local' => $compra->local?->nome,
            'pago_por' => $compra->pagoPor?->name,
            'parcelas' => $compra->parcelas_total ? $compra->parcelas_total.'x, total '.number_format((float) $compra->valor_total_parcelado, 2, ',', '.') : null,
            'observacao' => $compra->observacao,
            'pessoal' => $compra->ehPessoal(),
            'itens' => $compra->itens->map(fn (ItemCompra $i) => [
                'produto' => $i->produto?->nome,
                'quantidade' => (float) $i->quant_embalagem.' × '.(float) $i->num_embalagens,
                'preco_embalagem' => (float) $i->preco_embalagem,
                'divisao' => $i->divisao_congelada ? 'Ponderado' : ($i->dono_id ? $nomes[$i->dono_id] : 'Repartido'),
                'casa' => $i->ehDaCasa($compra->pago_por_id),
            ])->values()->all(),
        ];
    }

    private function criarParcelas(Compra $compra): void
    {
        $n = $compra->parcelas_total;
        $total = (float) $compra->valor_total_parcelado;
        $valor = round($total / $n, 2);
        for ($i = 1; $i <= $n; $i++) {
            $compra->parcelas()->create([
                'numero' => $i,
                'vencimento' => CarbonImmutable::parse($compra->data)->addMonthsNoOverflow($i - 1),
                'valor' => $i < $n ? $valor : round($total - $valor * ($n - 1), 2),
            ]);
        }
    }

    private function local(array $dados): ?int
    {
        if (! empty($dados['local_id'])) {
            return (int) $dados['local_id'];
        }

        $nome = trim((string) ($dados['local_nome'] ?? ''));

        return $nome === '' ? null : Local::firstOrCreate(['nome' => $nome])->id;
    }

    private function novoProduto(array $novo): int
    {
        return Produto::firstOrCreate(['nome' => trim($novo['nome'])], [
            'categoria_id' => $novo['categoria_id'] ?? null,
            'unidade' => $novo['unidade'] ?? 'unid',
        ])->id;
    }

    /** 'repartido' → null; id de pessoa → id. */
    private function dono(string|int $divisao): ?int
    {
        return $divisao === 'repartido' || $divisao === 'congelada' ? null : (int) $divisao;
    }
}
