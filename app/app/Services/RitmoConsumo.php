<?php

namespace App\Services;

use App\Models\ItemCompra;
use App\Models\Produto;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Ritmo de consumo dos produtos acompanhados (ver DESIGN.md, Fase 4; reaproveitado nas
 * sugestões da lista de compras, Fase 5).
 *
 * Usa as últimas compras que a pessoa vê (no máximo RECENTES dias distintos, para refletir o
 * ritmo atual), juntando as do mesmo dia:
 * - intervalo médio = dias entre a primeira e a última dessas compras ÷ nº de intervalos;
 * - quantidade por mês = quantidade média por compra × 30 ÷ intervalo médio;
 * - próxima compra prevista = última compra + intervalo médio.
 * Com menos de 2 dias de compra não há ritmo ("dados insuficientes").
 * Parado: sem compra há mais que o dobro do próprio intervalo (provavelmente deixou de ser
 * comprado); fica separado dos atrasos de verdade e não deve virar sugestão.
 */
class RitmoConsumo
{
    public const RECENTES = 7;

    /**
     * @return list<array{produto_id: int, nome: string, unidade: string, intervalo_dias: float|null,
     *                    por_mes: float|null, ultima: string, proxima: string|null, dias_para_proxima: int|null, parado: bool,
     *                    compras: list<array{data: string, quantidade: float, local: string}>}>
     *                    Com ritmo primeiro, pela próxima compra prevista; depois os sem ritmo, por nome; parados no fim.
     */
    public function calcular(User $user, ?CarbonImmutable $hoje = null): array
    {
        $hoje = ($hoje ?? CarbonImmutable::today())->startOfDay();

        $itens = ItemCompra::visiveisPara($user)
            ->join('produtos', 'produtos.id', '=', 'itens_compra.produto_id')
            ->leftJoin('locais', 'locais.id', '=', 'compras.local_id')
            ->where('produtos.acompanhado', true)
            ->whereDate('compras.data', '<=', $hoje->toDateString())
            ->orderByDesc('compras.data')
            ->get(['itens_compra.produto_id', 'compras.data', 'locais.nome as local',
                'itens_compra.quant_embalagem', 'itens_compra.num_embalagens'])
            ->groupBy('produto_id');

        $produtos = Produto::whereIn('id', $itens->keys())->get(['id', 'nome', 'unidade'])->keyBy('id');

        $resultado = $itens->map(function ($doProduto, $produtoId) use ($produtos, $hoje) {
            // Um registro por dia (mais recente primeiro), somando a quantidade.
            $compras = $doProduto
                ->groupBy(fn ($i) => substr((string) $i->getRawOriginal('data'), 0, 10))
                ->take(self::RECENTES)
                ->map(fn ($doDia, $data) => [
                    'data' => (string) $data,
                    'quantidade' => round($doDia->sum(fn ($i) => (float) $i->quant_embalagem * (float) $i->num_embalagens), 3),
                    'local' => $doDia->pluck('local')->filter()->unique()->implode(', ') ?: 'Sem local',
                ])
                ->values();

            $ultima = CarbonImmutable::parse($compras->first()['data']);
            $intervalo = null;
            if ($compras->count() >= 2) {
                $dias = CarbonImmutable::parse($compras->last()['data'])->diffInDays($ultima);
                $intervalo = $dias / ($compras->count() - 1);
            }
            $proxima = $intervalo ? $ultima->addDays((int) round($intervalo)) : null;

            return [
                'produto_id' => (int) $produtoId,
                'nome' => $produtos[$produtoId]->nome,
                'unidade' => $produtos[$produtoId]->unidade,
                'intervalo_dias' => $intervalo ? round($intervalo, 1) : null,
                'por_mes' => $intervalo ? round($compras->avg('quantidade') * 30 / $intervalo, 2) : null,
                'ultima' => $ultima->toDateString(),
                'proxima' => $proxima?->toDateString(),
                'dias_para_proxima' => $proxima ? (int) $hoje->diffInDays($proxima, false) : null,
                'parado' => $intervalo !== null && $ultima->diffInDays($hoje) > 2 * $intervalo,
                'compras' => $compras->all(),
            ];
        });

        return $resultado
            ->sortBy(fn ($r) => [$r['parado'] ? 1 : 0, $r['proxima'] === null ? 1 : 0, $r['proxima'] ?? '', $r['nome']])
            ->values()->all();
    }
}
