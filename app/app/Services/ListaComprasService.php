<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\ItemCompra;
use App\Models\ItemListaCompras;
use App\Models\Produto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regras da lista de compras (DESIGN.md, seção 7 e Fase 5, passo 1):
 * - lista da casa (dono nulo) visível aos dois; item pessoal só para o dono;
 * - produto não se repete na mesma lista;
 * - produtos com `entra_na_lista` falso (contas/serviços) ficam de fora.
 */
class ListaComprasService
{
    /** Sugere o que tem compra prevista até tantos dias à frente (ou atrasada). */
    public const DIAS_SUGESTAO = 7;

    /**
     * Adiciona um produto à lista da casa (`$pessoal` falso) ou à pessoal de quem adiciona.
     *
     * @throws ValidationException
     */
    public function adicionar(User $user, Produto $produto, ?float $quantidade, bool $pessoal = false): ItemListaCompras
    {
        if (! $produto->entra_na_lista) {
            throw ValidationException::withMessages(['produto_id' => "\"{$produto->nome}\" não entra na lista de compras."]);
        }

        $dono = $pessoal ? $user->id : null;

        if (ItemListaCompras::daLista($dono)->where('produto_id', $produto->id)->exists()) {
            $lista = $pessoal ? 'na sua lista' : 'na lista da casa';
            throw ValidationException::withMessages(['produto_id' => "\"{$produto->nome}\" já está {$lista}."]);
        }

        return ItemListaCompras::create([
            'produto_id' => $produto->id,
            'quantidade' => $this->validarQuantidade($quantidade),
            'user_id' => $dono,
        ]);
    }

    /** @throws ValidationException|AuthorizationException */
    public function mudarQuantidade(User $user, ItemListaCompras $item, ?float $quantidade): ItemListaCompras
    {
        $this->autorizar($user, $item);
        $item->update(['quantidade' => $this->validarQuantidade($quantidade)]);

        return $item;
    }

    /** @throws AuthorizationException */
    public function remover(User $user, ItemListaCompras $item): void
    {
        $this->autorizar($user, $item);
        $item->delete();
    }

    /**
     * Itens que a pessoa vê (casa + pessoais dela), com último preço e custo estimado.
     *
     * Último preço: a compra confirmada mais recente do produto que a pessoa vê, com preço > 0;
     * preço por unidade à vista = (total do item − desconto) ÷ quantidade, sem juros (como no histórico de preço).
     * Custo estimado = quantidade da lista (ou, vazia, a da última compra) × esse preço.
     *
     * @return list<array<string, mixed>>
     */
    public function itensPara(User $user): array
    {
        $itens = ItemListaCompras::visivelPara($user)->with('produto.categoria')->get();

        $ultimos = ItemCompra::visiveisPara($user)
            ->whereIn('itens_compra.produto_id', $itens->pluck('produto_id'))
            ->where('itens_compra.preco_total', '>', 0)
            ->leftJoin('locais', 'locais.id', '=', 'compras.local_id')
            ->orderBy('compras.data')->orderBy('itens_compra.id')
            ->get(['itens_compra.*', 'compras.data as compra_data', 'locais.nome as local_nome'])
            ->keyBy('produto_id'); // o último de cada produto fica

        return $itens->map(function (ItemListaCompras $i) use ($ultimos) {
            $u = $ultimos[$i->produto_id] ?? null;
            $ultimo = null;
            if ($u) {
                $quant = (float) $u->quant_embalagem * (float) $u->num_embalagens;
                $ultimo = $quant > 0 ? [
                    'data' => substr((string) $u->compra_data, 0, 10),
                    'local' => $u->local_nome,
                    'quantidade' => round($quant, 4),
                    'preco_unitario' => round(((float) $u->preco_total - (float) $u->desconto) / $quant, 4),
                ] : null;
            }
            $quantidade = $i->quantidade !== null ? (float) $i->quantidade : null;

            return [
                'id' => $i->id,
                'produto_id' => $i->produto_id,
                'produto' => $i->produto->nome,
                'categoria' => $i->produto->categoria?->nome ?? 'Sem categoria',
                'unidade' => $i->produto->unidade,
                'quantidade' => $quantidade,
                'casa' => $i->ehDaCasa(),
                'ultimo' => $ultimo,
                'custo_estimado' => $ultimo ? round(($quantidade ?? $ultimo['quantidade']) * $ultimo['preco_unitario'], 2) : null,
            ];
        })->sortBy([['categoria', 'asc'], ['produto', 'asc']])->values()->all();
    }

    /**
     * Dados do PDF A4 (view `lista.pdf`): os mesmos itens da tela (casa + pessoais de quem gera),
     * agrupados por categoria, com total do custo estimado.
     *
     * @return array<string, mixed>
     */
    public function dadosPdf(User $user): array
    {
        $itens = collect($this->itensPara($user));

        return [
            'grupos' => $itens->groupBy('categoria')->map->all()->all(),
            'quem' => $user->name,
            'geradaEm' => now(),
            'total' => round($itens->sum(fn ($i) => $i['custo_estimado'] ?? 0), 2),
            'quantidadeItens' => $itens->count(),
            'semPreco' => $itens->whereNull('custo_estimado')->count(),
        ];
    }

    /**
     * Sugestões pelo ritmo de consumo (DESIGN.md, Fase 5, passo 3): produtos acompanhados com
     * compra prevista até DIAS_SUGESTAO dias à frente ou atrasados; sem parados, sem contas/serviços
     * e sem o que já está numa lista que a pessoa vê. Quantidade = mediana das últimas compras;
     * vai para a lista da casa se a última compra (que a pessoa vê) foi da casa, senão para a pessoal.
     *
     * @return list<array{produto_id: int, produto: string, unidade: string, quantidade: float,
     *                    casa: bool, proxima: string, dias_para_proxima: int}>
     */
    public function sugestoes(User $user, ?CarbonImmutable $hoje = null): array
    {
        $naLista = ItemListaCompras::visivelPara($user)->pluck('produto_id')->flip();
        $foraDaLista = Produto::where('entra_na_lista', false)->pluck('id')->flip();

        $candidatos = collect(app(RitmoConsumo::class)->calcular($user, $hoje))
            ->filter(fn ($r) => $r['dias_para_proxima'] !== null && $r['dias_para_proxima'] <= self::DIAS_SUGESTAO
                && ! $r['parado'] && ! isset($naLista[$r['produto_id']]) && ! isset($foraDaLista[$r['produto_id']]));

        // Última compra visível de cada candidato: da casa ou pessoal?
        $ultimas = ItemCompra::visiveisPara($user)
            ->whereIn('itens_compra.produto_id', $candidatos->pluck('produto_id'))
            ->orderBy('compras.data')->orderBy('itens_compra.id')
            ->get(['itens_compra.produto_id', 'itens_compra.dono_id', 'itens_compra.divisao_congelada', 'compras.pago_por_id'])
            ->keyBy('produto_id');

        return $candidatos->map(fn ($r) => [
            'produto_id' => $r['produto_id'],
            'produto' => $r['nome'],
            'unidade' => $r['unidade'],
            'quantidade' => $this->quantidadeSugerida(array_column($r['compras'], 'quantidade'), $r['unidade']),
            'casa' => ! isset($ultimas[$r['produto_id']]) || $ultimas[$r['produto_id']]->ehDaCasa((int) $ultimas[$r['produto_id']]->pago_por_id),
            'proxima' => $r['proxima'],
            'dias_para_proxima' => $r['dias_para_proxima'],
        ])->sortBy([['dias_para_proxima', 'asc'], ['produto', 'asc']])->values()->all();
    }

    /**
     * Mediana das últimas compras (resiste a uma compra fora do comum, ao contrário da média);
     * em "unid", número inteiro, no mínimo 1.
     *
     * @param  list<float>  $quantidades
     */
    private function quantidadeSugerida(array $quantidades, string $unidade): float
    {
        sort($quantidades);
        $n = count($quantidades);
        $meio = intdiv($n, 2);
        $mediana = $n % 2 ? $quantidades[$meio] : ($quantidades[$meio - 1] + $quantidades[$meio]) / 2;

        return $unidade === 'unid' ? max(1.0, round($mediana)) : round($mediana, 3);
    }

    /**
     * Adiciona as sugestões escolhidas (recalculadas aqui: quantidade e lista não vêm de fora).
     *
     * @param  list<int>  $produtoIds
     * @return int quantas foram adicionadas
     */
    public function adicionarSugestoes(User $user, array $produtoIds, ?CarbonImmutable $hoje = null): int
    {
        $escolhidas = collect($this->sugestoes($user, $hoje))->whereIn('produto_id', $produtoIds);

        return DB::transaction(function () use ($user, $escolhidas) {
            $produtos = Produto::whereIn('id', $escolhidas->pluck('produto_id'))->get()->keyBy('id');
            foreach ($escolhidas as $s) {
                $this->adicionar($user, $produtos[$s['produto_id']], $s['quantidade'], pessoal: ! $s['casa']);
            }

            return $escolhidas->count();
        });
    }

    /**
     * Baixa automática (DESIGN.md, Fase 5, passo 4): cada produto da compra sai da lista da casa
     * e da lista pessoal de quem pagou. A lista pessoal da outra pessoa não muda.
     *
     * @return int quantos itens saíram da lista
     */
    public function darBaixa(Compra $compra): int
    {
        return ItemListaCompras::whereIn('produto_id', $compra->itens()->pluck('produto_id'))
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $compra->pago_por_id))
            ->delete();
    }

    /** Item pessoal de outra pessoa: nem vê, nem mexe. */
    private function autorizar(User $user, ItemListaCompras $item): void
    {
        if (! $item->vistoPor($user)) {
            throw new AuthorizationException('Item pessoal de outra pessoa.');
        }
    }

    /** Quantidade vazia é aceita ("comprar, sem quantidade definida"); se informada, maior que zero. */
    private function validarQuantidade(?float $quantidade): ?float
    {
        if ($quantidade !== null && $quantidade <= 0) {
            throw ValidationException::withMessages(['quantidade' => 'A quantidade deve ser maior que zero.']);
        }

        return $quantidade;
    }
}
