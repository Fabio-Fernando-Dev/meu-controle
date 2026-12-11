<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\UsoApi;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/** Quanto as leituras pelo Claude custaram (a chave da API é uma só para a casa). */
class UsoApiController extends Controller
{
    public function edit(): Response
    {
        $cotacao = (float) config('services.anthropic.usd_brl');
        $inicio = now()->startOfMonth()->subMonths(5);
        $usos = UsoApi::where('created_at', '>=', $inicio)->get(['tipo', 'custo_usd', 'created_at']);

        $resumo = fn (Collection $c) => [
            'leituras' => $c->count(),
            'usd' => round((float) $c->sum('custo_usd'), 4),
            'brl' => round((float) $c->sum('custo_usd') * $cotacao, 2),
        ];

        $meses = [];
        for ($m = 0; $m < 6; $m++) {
            $mes = now()->startOfMonth()->subMonths($m)->format('Y-m');
            $meses[] = ['mes' => $mes.'-01', ...$resumo($usos->filter(fn (UsoApi $u) => $u->created_at?->format('Y-m') === $mes))];
        }
        $doMes = $usos->filter(fn (UsoApi $u) => $u->created_at?->format('Y-m') === now()->format('Y-m'));

        return Inertia::render('settings/UsoApi', [
            'cotacao' => $cotacao,
            'mes' => [
                ...$resumo($doMes),
                'por_tipo' => $doMes->groupBy('tipo')->map($resumo)->sortKeys()->all(),
            ],
            'meses' => $meses,
            'ultimas' => UsoApi::with('user:id,name')->latest('id')->limit(20)->get()
                ->map(fn (UsoApi $u) => [
                    'id' => $u->id,
                    'quando' => $u->created_at?->toIso8601String(),
                    'tipo' => $u->tipo,
                    'quem' => $u->user?->name,
                    'modelo' => $u->modelo,
                    'tokens_entrada' => (int) $u->tokens_entrada,
                    'tokens_saida' => (int) $u->tokens_saida,
                    'usd' => (float) $u->custo_usd,
                    'brl' => round((float) $u->custo_usd * $cotacao, 2),
                ]),
        ]);
    }
}
