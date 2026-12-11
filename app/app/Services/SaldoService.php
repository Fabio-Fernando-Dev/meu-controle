<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\Reembolso;
use App\Models\Transferencia;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Saldo entre duas pessoas (ver DESIGN.md, 4. Divisão e saldo).
 *
 * Mesma lógica das colunas Valor_Joice/Valor_Fabio da planilha:
 * - em cada item, quem não pagou deve a própria parte a quem pagou;
 * - compra à vista conta na data; compra parcelada conta parcela a parcela;
 * - transferência de X para Y: Y passa a dever o valor a X;
 * - reembolso recebido por X: a parte de Y entra como dívida negativa de Y.
 *
 * O saldo é a soma de "lançamentos" datados (quem passa a dever quanto, a partir de quando);
 * o histórico mês a mês (Fase 4) soma os mesmos lançamentos.
 */
class SaldoService
{
    /**
     * @return array{b_deve_a: float, a_deve_b: float, saldo: float}
     *                                                               saldo > 0: B deve a A; saldo < 0: A deve a B.
     */
    public function calcular(User $a, User $b, ?CarbonInterface $ate = null): array
    {
        $ate = CarbonImmutable::parse($ate ?? now())->toDateString();
        $deve = $this->lancamentos($a, $b)
            ->filter(fn ($l) => $l['data'] <= $ate)
            ->groupBy('devedor')
            ->map(fn ($g) => $g->sum('valor'));

        $bDeve = (float) ($deve[$b->id] ?? 0);
        $aDeve = (float) ($deve[$a->id] ?? 0);

        return [
            'b_deve_a' => round($bDeve, 2),
            'a_deve_b' => round($aDeve, 2),
            'saldo' => round($bDeve - $aDeve, 2),
        ];
    }

    /**
     * Todos os lançamentos que mexem no saldo, em ordem de data.
     *
     * @return Collection<int, array{data: string, devedor: int, valor: float}>
     *                                                                          valor negativo: a dívida diminui.
     */
    public function lancamentos(User $a, User $b): Collection
    {
        $lancamentos = collect();
        $somar = function (CarbonInterface $data, int $devedor, float $valor) use ($lancamentos) {
            if ($valor != 0.0) {
                $lancamentos->push(['data' => $data->toDateString(), 'devedor' => $devedor, 'valor' => $valor]);
            }
        };

        $compras = Compra::query()
            ->where('status', 'confirmada')
            ->whereIn('pago_por_id', [$a->id, $b->id])
            ->with(['itens', 'parcelas'])
            ->get();

        foreach ($compras as $compra) {
            $outro = $compra->pago_por_id === $a->id ? $b->id : $a->id;
            $parte = $compra->itens->sum(fn ($item) => $this->parte($item->divisao_congelada, $item->dono_id, $outro, $item->valorEfetivo()));

            foreach ($this->vencimentos($compra) as [$data, $fracao]) {
                $somar($data, $outro, $parte * $fracao);
            }
        }

        foreach (Transferencia::all() as $t) {
            if (in_array($t->para_id, [$a->id, $b->id], true)) {
                $somar($t->data, $t->para_id, (float) $t->valor);
            }
        }

        foreach (Reembolso::all() as $r) {
            $outro = $r->recebido_por_id === $a->id ? $b->id : $a->id;
            $somar($r->data, $outro, -$this->parte(null, $r->dono_id, $outro, (float) $r->valor));
        }

        return $lancamentos->sortBy('data')->values();
    }

    /**
     * Saldo no fim de cada mês, do primeiro lançamento até hoje (o mês atual vale até hoje),
     * e as transferências entre os dois, da mais recente para a mais antiga.
     *
     * @return array{pontos: list<array{mes: string, saldo: float, transferido: float}>,
     *               transferencias: list<array{data: string, de: string, para: string, valor: float}>}
     *               saldo > 0: B deve a A; transferido: soma das transferências do mês.
     */
    public function historico(User $a, User $b, ?CarbonInterface $hoje = null): array
    {
        $hoje = CarbonImmutable::parse($hoje ?? now())->startOfDay();
        $lancamentos = $this->lancamentos($a, $b)->filter(fn ($l) => $l['data'] <= $hoje->toDateString());
        $transferencias = Transferencia::whereIn('para_id', [$a->id, $b->id])
            ->whereDate('data', '<=', $hoje->toDateString())
            ->orderByDesc('data')->orderByDesc('id')->get();

        $pontos = [];
        if ($lancamentos->isNotEmpty()) {
            $sinal = fn ($l) => $l['devedor'] === $b->id ? $l['valor'] : -$l['valor'];
            $porMes = $lancamentos->groupBy(fn ($l) => substr($l['data'], 0, 7))->map(fn ($g) => $g->sum($sinal));
            $transferidoMes = $transferencias->groupBy(fn ($t) => $t->data->format('Y-m'))->map(fn ($g) => $g->sum('valor'));

            $saldo = 0.0;
            $inicio = CarbonImmutable::parse($lancamentos->first()['data'])->startOfMonth();
            for ($m = $inicio; $m->lte($hoje); $m = $m->addMonth()) {
                $saldo += $porMes[$m->format('Y-m')] ?? 0;
                $pontos[] = [
                    'mes' => $m->format('Y-m'),
                    'saldo' => round($saldo, 2),
                    'transferido' => round((float) ($transferidoMes[$m->format('Y-m')] ?? 0), 2),
                ];
            }
        }

        $nomes = [$a->id => $a->name, $b->id => $b->name];

        return [
            'pontos' => $pontos,
            'transferencias' => $transferencias->map(fn (Transferencia $t) => [
                'data' => $t->data->toDateString(),
                'de' => $nomes[$t->de_id] ?? '?',
                'para' => $nomes[$t->para_id] ?? '?',
                'valor' => round((float) $t->valor, 2),
            ])->all(),
        ];
    }

    /** Parte de uma pessoa num valor, conforme a divisão. */
    private function parte(?array $congelada, ?int $donoId, int $pessoa, float $valor): float
    {
        if ($congelada !== null) {
            return (float) ($congelada[$pessoa] ?? 0);
        }

        if ($donoId === null) {
            return $valor / 2;
        }

        return $donoId === $pessoa ? $valor : 0.0;
    }

    /**
     * Quando a compra conta no saldo e com que fração: à vista, tudo na data;
     * parcelada, cada parcela no vencimento (nunca antes da data da compra).
     *
     * @return list<array{0: CarbonInterface, 1: float}>
     */
    private function vencimentos(Compra $compra): array
    {
        $total = (float) $compra->parcelas->sum('valor');

        if (! $compra->parcelas_total || $compra->parcelas->isEmpty() || $total == 0.0) {
            return [[$compra->data, 1.0]];
        }

        return $compra->parcelas
            ->map(fn ($p) => [$p->vencimento->max($compra->data), (float) $p->valor / $total])
            ->all();
    }
}
