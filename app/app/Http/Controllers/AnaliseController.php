<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AnaliseService;
use App\Services\FiltroAnalise;
use App\Services\RitmoConsumo;
use App\Services\SaldoService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Tela Análises (ver DESIGN.md, Fase 4). */
class AnaliseController extends Controller
{
    public function __invoke(Request $request, AnaliseService $analise, RitmoConsumo $ritmo, SaldoService $saldos): Response
    {
        $user = $request->user();
        $filtro = FiltroAnalise::deRequest($request);
        $linhas = $analise->linhas($user, $filtro);

        $produtos = $analise->produtosComPreco($user);
        // Só produtos que a pessoa pode ver comprados; outro id é ignorado.
        $produto = collect($produtos)->firstWhere('id', $request->integer('produto'));

        return Inertia::render('Analises', [
            'filtro' => $filtro->paraArray(),
            'resumo' => [
                'total' => round($linhas->sum('valor'), 2),
                'compras' => $linhas->pluck('compra_id')->unique()->count(),
                'meses' => $linhas->pluck('mes')->unique()->count(),
            ],
            'gastos' => $analise->gastos($linhas, $filtro),
            'produtos' => $produtos,
            'compromissos' => $analise->compromissos($user, $filtro),
            'preco' => $produto ? [
                'produto' => $produto,
                ...$analise->precos($user, $produto['id'], $filtro),
            ] : null,
            // Ritmo atual: não depende dos filtros.
            'ritmo' => $ritmo->calcular($user),
            'saldo' => $this->saldo($saldos),
        ]);
    }

    /** Histórico do saldo da casa (o mesmo para os dois; não depende dos filtros). */
    private function saldo(SaldoService $saldos): ?array
    {
        [$a, $b] = User::orderBy('id')->take(2)->get()->pad(2, null)->all();
        if (! $a || ! $b) {
            return null;
        }

        return [
            'a' => $a->name,
            'b' => $b->name,
            ...$saldos->historico($a, $b),
        ];
    }
}
