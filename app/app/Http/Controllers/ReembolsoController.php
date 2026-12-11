<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReembolsoRequest;
use App\Models\Reembolso;
use App\Models\User;
use App\Services\HistoricoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Dinheiro devolvido por terceiros. Reembolso pessoal (recebido e todo de uma pessoa) só ela vê. */
class ReembolsoController extends Controller
{
    private const CAMPOS = ['data', 'de_quem', 'recebido_por_id', 'dono_id', 'valor', 'observacao'];

    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('reembolsos/Index', [
            'reembolsos' => Reembolso::query()
                ->where(fn (Builder $q) => $q
                    ->where('recebido_por_id', $user->id)
                    ->orWhereNull('dono_id')
                    ->orWhereColumn('dono_id', '<>', 'recebido_por_id'))
                ->orderByDesc('data')->orderByDesc('id')->get()
                ->map(fn (Reembolso $r) => [
                    'id' => $r->id,
                    'data' => $r->data->toDateString(),
                    'de_quem' => $r->de_quem,
                    'recebido_por_id' => $r->recebido_por_id,
                    'dono_id' => $r->dono_id,
                    'valor' => (float) $r->valor,
                    'observacao' => $r->observacao,
                ]),
            'hoje' => now()->toDateString(),
        ]);
    }

    public function store(ReembolsoRequest $request): RedirectResponse
    {
        $this->garantirPermissao($request->validated(), $request->user());
        $r = Reembolso::create($request->validated());
        HistoricoService::registrar($r, 'criou', null, $r->only(self::CAMPOS));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Reembolso registrado.']);

        return to_route('reembolsos.index');
    }

    public function update(ReembolsoRequest $request, Reembolso $reembolso): RedirectResponse
    {
        $this->garantirPermissao($reembolso->only(self::CAMPOS), $request->user());
        $this->garantirPermissao($request->validated(), $request->user());
        $antes = $reembolso->only(self::CAMPOS);
        $reembolso->update($request->validated());
        HistoricoService::registrar($reembolso, 'alterou', $antes, $reembolso->only(self::CAMPOS));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Reembolso atualizado.']);

        return to_route('reembolsos.index');
    }

    public function destroy(Request $request, Reembolso $reembolso): RedirectResponse
    {
        $this->garantirPermissao($reembolso->only(self::CAMPOS), $request->user());
        HistoricoService::registrar($reembolso, 'excluiu', $reembolso->only(self::CAMPOS), null);
        $reembolso->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Reembolso excluído.']);

        return to_route('reembolsos.index');
    }

    /** Reembolso pessoal de outra pessoa: não pode ser lançado nem mexido. */
    private function garantirPermissao(array $dados, User $user): void
    {
        $pessoal = isset($dados['dono_id']) && (int) $dados['dono_id'] === (int) $dados['recebido_por_id'];
        abort_if($pessoal && (int) $dados['recebido_por_id'] !== $user->id, 403, 'Reembolso pessoal só quem recebeu pode lançar.');
    }
}
