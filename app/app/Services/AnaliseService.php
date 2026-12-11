<?php

namespace App\Services;

use App\Models\Categoria;
use App\Models\Compra;
use App\Models\ItemCompra;
use App\Models\Local;
use App\Models\Produto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Base dos gráficos (ver DESIGN.md, Fase 4): transforma as compras em "linhas de gasto".
 *
 * - Só compras confirmadas e só os itens que a pessoa pode ver (itens pessoais do outro nunca entram).
 * - Visão "minha parte": parte da pessoa no item (pessoal + metade do Repartido + itens com a divisão dela).
 *   Visão "o que eu paguei": valor inteiro dos itens das compras que ela pagou.
 * - Data da compra: uma linha por item, na data da compra.
 *   Mês da parcela: compra parcelada vira uma linha por item e parcela, no vencimento, na proporção da parcela.
 * - Valor com juros e desconto (valorEfetivo); itens que não custam nada à pessoa ficam de fora.
 */
class AnaliseService
{
    /**
     * @return Collection<int, array{data: string, mes: string, compra_id: int, produto_id: int, categoria_id: int|null,
     *                                local_id: int|null, pago_por_id: int, dono_id: int|null, casa: bool, valor: float, quantidade: float}>
     */
    public function linhas(User $user, FiltroAnalise $filtro, ?array $compraIds = null): Collection
    {
        $compras = Compra::query()
            ->visivelPara($user)
            // Só estas compras (ex.: parceladas em andamento); a visibilidade continua valendo.
            ->when($compraIds !== null, fn ($q) => $q->whereIn('compras.id', $compraIds))
            ->where('status', 'confirmada')
            ->when($filtro->visao === FiltroAnalise::PAGUEI, fn ($q) => $q->where('pago_por_id', $user->id))
            // Parcelas vencem depois da compra: no modo parcela basta a compra ser anterior ao fim.
            ->when($filtro->data === FiltroAnalise::DATA_COMPRA,
                fn ($q) => $q->whereBetween('data', [$filtro->inicio->toDateString(), $filtro->fim->toDateString()]),
                fn ($q) => $q->whereDate('data', '<=', $filtro->fim->toDateString()))
            ->with(['itens.produto', 'parcelas'])
            ->get();

        $linhas = collect();

        foreach ($compras as $compra) {
            $datas = $this->datas($compra, $filtro);
            if ($datas === []) {
                continue;
            }

            foreach ($compra->itensVisiveisPara($user) as $item) {
                $casa = $item->ehDaCasa($compra->pago_por_id);
                if (($filtro->escopo === FiltroAnalise::CASA && ! $casa) || ($filtro->escopo === FiltroAnalise::PESSOAL && $casa)) {
                    continue;
                }

                $valor = $this->valor($item, $user, $filtro);
                if ($valor == 0.0) {
                    continue;
                }

                foreach ($datas as [$data, $fracao]) {
                    $linhas->push([
                        'data' => $data,
                        'mes' => substr($data, 0, 7),
                        'compra_id' => $compra->id,
                        'produto_id' => $item->produto_id,
                        'categoria_id' => $item->produto?->categoria_id,
                        'local_id' => $compra->local_id,
                        'pago_por_id' => $compra->pago_por_id,
                        'dono_id' => $item->dono_id,
                        'casa' => $casa,
                        'valor' => $valor * $fracao,
                        // Quantidade do item inteiro (não só a minha parte), na fração da parcela.
                        'quantidade' => (float) $item->quant_embalagem * (float) $item->num_embalagens * $fracao,
                    ]);
                }
            }
        }

        return $linhas;
    }

    /**
     * Gasto por mês (casa × pessoal, todos os meses do período), categoria, local e divisão.
     * Categorias e locais: os 10 maiores; o resto vira "Demais categorias"/"Demais locais".
     *
     * @return array{meses: list<array{mes: string, casa: float, pessoal: float}>,
     *               categorias: list<array{nome: string, valor: float}>,
     *               locais: list<array{nome: string, valor: float}>,
     *               divisoes: list<array{nome: string, valor: float}>,
     *               produtos: list<array{nome: string, unidade: string, valor: float, percentual: float, quantidade: float, compras: int}>}
     */
    public function gastos(Collection $linhas, FiltroAnalise $filtro): array
    {
        $porMes = $linhas->groupBy('mes');
        $meses = [];
        for ($m = $filtro->inicio->startOfMonth(); $m->lte($filtro->fim); $m = $m->addMonth()) {
            $doMes = $porMes->get($m->format('Y-m'), collect());
            $meses[] = [
                'mes' => $m->format('Y-m'),
                'casa' => round($doMes->where('casa', true)->sum('valor'), 2),
                'pessoal' => round($doMes->where('casa', false)->sum('valor'), 2),
            ];
        }

        $categorias = Categoria::whereIn('id', $linhas->pluck('categoria_id')->filter()->unique())->pluck('nome', 'id');
        $locais = Local::whereIn('id', $linhas->pluck('local_id')->filter()->unique())->pluck('nome', 'id');
        $pessoas = User::pluck('name', 'id');

        return [
            'meses' => $meses,
            'categorias' => $this->ranking($linhas, fn ($l) => $categorias[$l['categoria_id']] ?? 'Sem categoria', 'Demais categorias'),
            'locais' => $this->ranking($linhas, fn ($l) => $locais[$l['local_id']] ?? 'Sem local', 'Demais locais'),
            'divisoes' => $this->ranking($linhas, fn ($l) => $l['dono_id'] === null ? 'Repartido' : ($pessoas[$l['dono_id']] ?? '?'), null),
            'produtos' => $this->produtosQueMaisPesam($linhas),
        ];
    }

    /**
     * Produtos com pelo menos uma compra visível, para a busca do histórico de preço.
     *
     * @return list<array{id: int, nome: string, unidade: string, aliases: list<string>, usos: int}>
     */
    public function produtosComPreco(User $user): array
    {
        $usos = ItemCompra::visiveisPara($user)
            ->groupBy('itens_compra.produto_id')
            ->selectRaw('itens_compra.produto_id, count(*) as usos')
            ->pluck('usos', 'produto_id');

        return Produto::with('aliases:id,produto_id,alias')
            ->whereIn('id', $usos->keys())->orderBy('nome')
            ->get(['id', 'nome', 'unidade'])
            ->map(fn (Produto $p) => [
                'id' => $p->id,
                'nome' => $p->nome,
                'unidade' => $p->unidade,
                'aliases' => $p->aliases->pluck('alias')->all(),
                'usos' => (int) $usos[$p->id],
            ])->all();
    }

    /**
     * Histórico de preço de um produto no período (substitui a aba "Calculadora").
     * Preço por unidade pago à vista: (total do item − desconto) ÷ quantidade, sem juros.
     * Preço zero (brinde) fica de fora. Por mercado: preço médio ponderado pela quantidade,
     * do mais barato para o mais caro.
     *
     * @return array{pontos: list<array{data: string, preco: float, local: string, quantidade: float}>,
     *               mercados: list<array{local: string, medio: float, ultimo: float, data_ultimo: string, compras: int}>}
     */
    public function precos(User $user, int $produtoId, FiltroAnalise $filtro): array
    {
        $itens = ItemCompra::visiveisPara($user)
            ->where('itens_compra.produto_id', $produtoId)
            ->whereBetween('compras.data', [$filtro->inicio->toDateString(), $filtro->fim->toDateString()])
            ->where('itens_compra.preco_total', '>', 0)
            ->leftJoin('locais', 'locais.id', '=', 'compras.local_id')
            ->orderBy('compras.data')->orderBy('itens_compra.id')
            ->get(['compras.data', 'locais.nome as local', 'itens_compra.preco_total', 'itens_compra.desconto',
                'itens_compra.quant_embalagem', 'itens_compra.num_embalagens']);

        $pontos = $itens
            ->map(fn ($i) => [
                'data' => substr((string) $i->getRawOriginal('data'), 0, 10),
                'local' => $i->local ?? 'Sem local',
                'quantidade' => (float) $i->quant_embalagem * (float) $i->num_embalagens,
                'pago' => (float) $i->preco_total - (float) $i->desconto,
            ])
            ->filter(fn ($p) => $p['quantidade'] > 0 && $p['pago'] > 0)
            ->values();

        $mercados = $pontos->groupBy('local')->map(fn (Collection $g, $local) => [
            'local' => (string) $local,
            'medio' => round($g->sum('pago') / $g->sum('quantidade'), 2),
            'ultimo' => round($g->last()['pago'] / $g->last()['quantidade'], 2),
            'data_ultimo' => $g->last()['data'],
            'compras' => $g->count(),
        ])->sortBy('medio')->values()->all();

        return [
            'pontos' => $pontos->map(fn ($p) => [
                'data' => $p['data'],
                'preco' => round($p['pago'] / $p['quantidade'], 2),
                'local' => $p['local'],
                'quantidade' => round($p['quantidade'], 3),
            ])->all(),
            'mercados' => $mercados,
        ];
    }

    /**
     * Compromissos futuros (substitui a aba "Hist. de Parcel."): parcelas que vencem depois de hoje,
     * seguindo a visão (minha parte / o que eu pago) e o escopo do filtro; o período não se aplica.
     *
     * @return array{meses: list<array{mes: string, valor: float}>,
     *               compras: list<array{id: int, data: string, local: string, descricao: string, parcelas: int,
     *                                   pagas: int, valor_parcela: float, falta: float, ultima: string}>}
     */
    public function compromissos(User $user, FiltroAnalise $filtro, ?CarbonImmutable $hoje = null): array
    {
        $hoje = ($hoje ?? CarbonImmutable::today())->toDateString();
        $todas = new FiltroAnalise(
            CarbonImmutable::create(2000), CarbonImmutable::create(2100),
            $filtro->visao, FiltroAnalise::DATA_PARCELA, $filtro->escopo,
        );
        // Só as compras parceladas com alguma parcela a vencer (não percorre todo o histórico).
        $emAberto = Compra::where('parcelas_total', '>', 1)
            ->whereHas('parcelas', fn ($q) => $q->whereDate('vencimento', '>', $hoje))
            ->pluck('id')->all();
        $linhas = $this->linhas($user, $todas, $emAberto);

        $futuras = $linhas->filter(fn ($l) => $l['data'] > $hoje);
        $emAndamento = $futuras->pluck('compra_id')->unique();

        $compras = Compra::with('local')->whereIn('id', $emAndamento)->get()->keyBy('id');
        $produtos = Produto::whereIn('id', $linhas->whereIn('compra_id', $emAndamento)->pluck('produto_id')->unique())->pluck('nome', 'id');

        $tabela = $linhas->whereIn('compra_id', $emAndamento)->groupBy('compra_id')
            ->map(function (Collection $g, $id) use ($compras, $produtos, $hoje) {
                $porVencimento = $g->groupBy('data')->map(fn ($d) => $d->sum('valor'))->sortKeys();
                $restantes = $porVencimento->filter(fn ($v, $data) => $data > $hoje);
                $nomes = $g->pluck('produto_id')->unique()->map(fn ($p) => $produtos[$p] ?? '?')->values();
                $compra = $compras[$id];

                return [
                    'id' => (int) $id,
                    'data' => $compra->data->toDateString(),
                    'local' => $compra->local?->nome ?? 'Sem local',
                    'descricao' => $nomes->take(2)->implode(', ').($nomes->count() > 2 ? ' e mais '.($nomes->count() - 2) : ''),
                    'parcelas' => $porVencimento->count(),
                    'pagas' => $porVencimento->count() - $restantes->count(),
                    'valor_parcela' => round($restantes->first(), 2),
                    'falta' => round($restantes->sum(), 2),
                    'ultima' => (string) $porVencimento->keys()->last(),
                ];
            })
            ->sortBy([['ultima', 'asc'], ['id', 'asc']])->values()->all();

        $meses = $futuras->groupBy('mes')->map(fn ($g, $mes) => ['mes' => (string) $mes, 'valor' => round($g->sum('valor'), 2)])
            ->sortKeys()->values()->all();

        return ['meses' => $meses, 'compras' => $tabela];
    }

    /**
     * Os 15 produtos com mais gasto no filtro: valor, % do total, quantidade e nº de compras.
     */
    private function produtosQueMaisPesam(Collection $linhas): array
    {
        $total = $linhas->sum('valor');
        $top = $linhas->groupBy('produto_id')
            ->map(fn (Collection $g) => [
                'produto_id' => $g->first()['produto_id'],
                'valor' => $g->sum('valor'),
                'quantidade' => $g->sum('quantidade'),
                'compras' => $g->pluck('compra_id')->unique()->count(),
            ])
            ->sortByDesc('valor')->take(15)->values();

        $produtos = Produto::whereIn('id', $top->pluck('produto_id'))->get(['id', 'nome', 'unidade'])->keyBy('id');

        return $top->map(fn ($p) => [
            'nome' => $produtos[$p['produto_id']]->nome,
            'unidade' => $produtos[$p['produto_id']]->unidade,
            'valor' => round($p['valor'], 2),
            'percentual' => $total > 0 ? round($p['valor'] * 100 / $total, 1) : 0.0,
            'quantidade' => round($p['quantidade'], 3),
            'compras' => $p['compras'],
        ])->all();
    }

    /** Soma por nome, do maior para o menor; além de 10, o resto vira $resto (null = sem limite). */
    private function ranking(Collection $linhas, callable $nome, ?string $resto): array
    {
        $somas = $linhas->groupBy($nome)->map(fn ($g) => $g->sum('valor'))->sortDesc();

        if ($resto !== null && $somas->count() > 10) {
            $somas = $somas->take(10)->put($resto, $somas->slice(10)->sum());
        }

        return $somas->map(fn ($v, $n) => ['nome' => (string) $n, 'valor' => round($v, 2)])->values()->all();
    }

    private function valor(ItemCompra $item, User $user, FiltroAnalise $filtro): float
    {
        return $filtro->visao === FiltroAnalise::PAGUEI ? $item->valorEfetivo() : $item->partePara($user->id);
    }

    /**
     * Datas em que a compra conta, dentro do período, com a fração do valor em cada uma.
     *
     * @return list<array{0: string, 1: float}>
     */
    private function datas(Compra $compra, FiltroAnalise $filtro): array
    {
        $total = (float) $compra->parcelas->sum('valor');

        if ($filtro->data === FiltroAnalise::DATA_COMPRA || ! $compra->parcelas_total || $total == 0.0) {
            $noPeriodo = $compra->data->betweenIncluded($filtro->inicio, $filtro->fim);

            return $noPeriodo ? [[$compra->data->toDateString(), 1.0]] : [];
        }

        return $compra->parcelas
            ->filter(fn ($p) => $p->vencimento->betweenIncluded($filtro->inicio, $filtro->fim))
            ->map(fn ($p) => [$p->vencimento->toDateString(), (float) $p->valor / $total])
            ->values()
            ->all();
    }
}
