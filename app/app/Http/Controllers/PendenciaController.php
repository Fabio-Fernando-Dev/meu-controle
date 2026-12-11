<?php

namespace App\Http\Controllers;

use App\Models\Categoria;
use App\Models\Pendencia;
use App\Models\Produto;
use App\Models\Reembolso;
use App\Models\User;
use App\Services\HistoricoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Itens da importação (e, mais tarde, do fluxo) que precisam de uma decisão manual. */
class PendenciaController extends Controller
{
    /** Ações que só marcam a pendência como resolvida, por tipo. */
    private const ACOES = [
        'produto_conflitante' => ['manter', 'usar_alternativa'],
        'quase_duplicado' => ['manter', 'lancar_reembolso'],
        'parcelado_sem_compra' => ['descartar'],
        'linha_incompleta' => ['descartar'],
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $resolvidas = $request->boolean('resolvidas');

        $pendencias = Pendencia::visivelPara($user)
            ->when($resolvidas, fn ($q) => $q->whereNotNull('resolvida_em')->latest('resolvida_em'),
                fn ($q) => $q->abertas()->orderBy('tipo')->orderBy('id'))
            ->with(['resolvidaPor:id,name'])
            ->get();

        $produtos = Produto::with('categoria:id,nome')
            ->whereIn('id', $pendencias->where('tipo', 'produto_conflitante')->pluck('dados.produto_id'))
            ->get()->keyBy('id');

        return Inertia::render('pendencias/Index', [
            'pendencias' => $pendencias->map(fn (Pendencia $p) => [
                'id' => $p->id,
                'tipo' => $p->tipo,
                'variante' => $p->variante(),
                'origem' => $p->origem,
                'mensagem' => $p->mensagem,
                'dados' => $p->dados,
                'privada' => $p->dono_id !== null,
                'produto_atual' => ($prod = $produtos[$p->dados['produto_id'] ?? 0] ?? null)
                    ? ['nome' => $prod->nome, 'categoria' => $prod->categoria?->nome, 'unidade' => $prod->unidade] : null,
                'resolvida_em' => $p->resolvida_em?->toIso8601String(),
                'resolvida_por' => $p->resolvidaPor?->name,
                'resolucao' => $p->resolucao,
            ]),
            'resolvidas' => $resolvidas,
            'contagem' => [
                'abertas' => Pendencia::visivelPara($user)->abertas()->count(),
                'resolvidas' => Pendencia::visivelPara($user)->whereNotNull('resolvida_em')->count(),
            ],
        ]);
    }

    public function resolver(Request $request, Pendencia $pendencia): RedirectResponse
    {
        $user = $request->user();
        $this->garantirAcesso($pendencia, $user);
        abort_if($pendencia->resolvida_em !== null, 409, 'Pendência já resolvida.');

        $acao = $request->validate([
            'acao' => ['required', Rule::in(self::ACOES[$pendencia->tipo] ?? [])],
        ])['acao'];

        DB::transaction(function () use ($pendencia, $acao, $user) {
            match ($acao) {
                'usar_alternativa' => $this->usarAlternativa($pendencia),
                'lancar_reembolso' => $this->lancarReembolso($pendencia),
                default => null,
            };
            $pendencia->resolver($user, $acao);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($acao) {
            'usar_alternativa' => 'Produto atualizado.',
            'lancar_reembolso' => 'Reembolso lançado.',
            default => 'Pendência resolvida.',
        }]);

        return back();
    }

    public function reabrir(Request $request, Pendencia $pendencia): RedirectResponse
    {
        $this->garantirAcesso($pendencia, $request->user());
        $pendencia->update(['resolvida_em' => null, 'resolvida_por_id' => null, 'resolucao' => null]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pendência reaberta. O que foi lançado ou alterado continua valendo.']);

        return back();
    }

    private function garantirAcesso(Pendencia $pendencia, User $user): void
    {
        abort_unless($pendencia->dono_id === null || $pendencia->dono_id === $user->id, 404);
    }

    private function usarAlternativa(Pendencia $pendencia): void
    {
        $produto = Produto::findOrFail($pendencia->dados['produto_id']);
        $alt = $pendencia->dados['alternativa'];
        $produto->update([
            'categoria_id' => Categoria::firstOrCreate(['nome' => $alt['categoria']])->id,
            'unidade' => $alt['unidade'],
        ]);
    }

    private function lancarReembolso(Pendencia $pendencia): void
    {
        abort_unless($pendencia->variante() === 'reembolso', 422);
        $d = $pendencia->dados;
        $recebeu = User::where('name', $d['pagou'])->firstOrFail();
        $dono = $d['divisao'] === 'Repartido' ? null : User::where('name', $d['divisao'])->value('id');

        $r = Reembolso::create([
            'data' => $d['data'],
            'de_quem' => $d['local'],
            'recebido_por_id' => $recebeu->id,
            'dono_id' => $dono,
            'valor' => abs((float) $d['total']),
            'observacao' => "Lançado da pendência {$pendencia->origem}",
        ]);
        HistoricoService::registrar($r, 'criou', null, $r->only(['data', 'de_quem', 'recebido_por_id', 'dono_id', 'valor', 'observacao']));
    }
}
