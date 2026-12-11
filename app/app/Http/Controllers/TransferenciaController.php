<?php

namespace App\Http\Controllers;

use App\Http\Requests\TransferenciaRequest;
use App\Models\Transferencia;
use App\Services\HistoricoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Transferências entre os dois (acertos): visíveis e editáveis por ambos. */
class TransferenciaController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('transferencias/Index', [
            'transferencias' => Transferencia::orderByDesc('data')->orderByDesc('id')->get()
                ->map(fn (Transferencia $t) => [
                    'id' => $t->id,
                    'data' => $t->data->toDateString(),
                    'de_id' => $t->de_id,
                    'para_id' => $t->para_id,
                    'valor' => (float) $t->valor,
                    'observacao' => $t->observacao,
                ]),
            'sugestao' => $request->only(['de_id', 'para_id', 'valor']),
            'hoje' => now()->toDateString(),
        ]);
    }

    public function store(TransferenciaRequest $request): RedirectResponse
    {
        $t = Transferencia::create($request->validated());
        HistoricoService::registrar($t, 'criou', null, $t->only(['data', 'de_id', 'para_id', 'valor', 'observacao']));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Transferência registrada.']);

        return to_route('transferencias.index');
    }

    public function update(TransferenciaRequest $request, Transferencia $transferencia): RedirectResponse
    {
        $antes = $transferencia->only(['data', 'de_id', 'para_id', 'valor', 'observacao']);
        $transferencia->update($request->validated());
        HistoricoService::registrar($transferencia, 'alterou', $antes, $transferencia->only(array_keys($antes)));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Transferência atualizada.']);

        return to_route('transferencias.index');
    }

    public function destroy(Transferencia $transferencia): RedirectResponse
    {
        HistoricoService::registrar($transferencia, 'excluiu', $transferencia->only(['data', 'de_id', 'para_id', 'valor', 'observacao']), null);
        $transferencia->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Transferência excluída.']);

        return to_route('transferencias.index');
    }
}
