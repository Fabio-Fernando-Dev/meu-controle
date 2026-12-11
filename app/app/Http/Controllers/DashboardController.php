<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use App\Models\Envio;
use App\Models\ItemCompra;
use App\Models\Parcela;
use App\Models\Pendencia;
use App\Models\User;
use App\Services\CompraApresentador;
use App\Services\GeradorAssinaturas;
use App\Services\ListaComprasService;
use App\Services\SaldoService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, SaldoService $saldos, GeradorAssinaturas $assinaturas, ListaComprasService $lista): Response
    {
        // Lançamentos mensais das assinaturas que chegaram ao dia (não duplica o mês).
        $assinaturas->gerar();
        $user = $request->user();
        [$a, $b] = User::orderBy('id')->take(2)->get()->pad(2, null)->all();

        $saldo = null;
        if ($a && $b) {
            $s = $saldos->calcular($a, $b);
            // saldo > 0: B deve a A.
            [$devedor, $credor] = $s['saldo'] >= 0 ? [$b, $a] : [$a, $b];
            $saldo = [
                'valor' => abs($s['saldo']),
                'devedor' => ['id' => $devedor->id, 'nome' => $devedor->name],
                'credor' => ['id' => $credor->id, 'nome' => $credor->name],
            ];
        }

        $mes = Compra::visivelPara($user)
            ->whereBetween('data', [now()->startOfMonth()->toDateString(), now()->toDateString()])
            ->with('itens')->get();
        $casaNoMes = $mes->flatMap(fn (Compra $c) => $c->itens->filter(fn (ItemCompra $i) => $i->ehDaCasa($c->pago_por_id)));

        $futuras = Parcela::query()
            ->where('vencimento', '>', now()->endOfMonth())
            ->whereHas('compra', fn ($q) => $q->visivelPara($user))
            ->with('compra.itens')
            ->get()
            ->sum(function (Parcela $p) use ($user) {
                $compra = $p->compra;
                $total = (float) $compra->valor_total_parcelado;
                if ($total == 0.0) {
                    return 0;
                }
                $minha = $compra->itensVisiveisPara($user)->sum(fn (ItemCompra $i) => $i->partePara($user->id));

                return (float) $p->valor * $minha / $total;
            });

        $itensLista = collect($lista->itensPara($user));

        return Inertia::render('Dashboard', [
            'lista' => [
                'casa' => $itensLista->where('casa', true)->count(),
                'meus' => $itensLista->where('casa', false)->count(),
                'custo_estimado' => round($itensLista->sum(fn ($i) => $i['custo_estimado'] ?? 0), 2),
                'sugestoes' => count($lista->sugestoes($user)),
            ],
            'saldo' => $saldo,
            'mes' => [
                'casa' => round($casaNoMes->sum(fn (ItemCompra $i) => $i->valorEfetivo()), 2),
                'minha_parte' => round($mes->sum(fn (Compra $c) => $c->itensVisiveisPara($user)->sum(fn (ItemCompra $i) => $i->partePara($user->id))), 2),
                'compras' => $mes->count(),
            ],
            'parcelas_futuras' => round($futuras, 2),
            'pendencias' => Pendencia::visivelPara($user)->abertas()->count(),
            'envios' => [
                'aguardando' => Envio::de($user)->where('status', Envio::AGUARDANDO_REVISAO)->count(),
                'processando' => Envio::de($user)->where('status', Envio::PROCESSANDO)->count(),
                'falharam' => Envio::de($user)->where('status', Envio::FALHOU)->count(),
            ],
            'ultimas' => Compra::visivelPara($user)
                ->with(['itens', 'local', 'pagoPor'])
                ->orderByDesc('data')->orderByDesc('id')
                ->take(8)->get()
                ->map(fn (Compra $c) => CompraApresentador::resumo($c, $user)),
        ]);
    }
}
