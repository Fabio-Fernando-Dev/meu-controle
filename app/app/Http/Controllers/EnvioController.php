<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessarEnvio;
use App\Models\Envio;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Fotos e áudios enviados por mim que ainda não viraram compra. */
class EnvioController extends Controller
{
    private const LIMITE_FOTO_KB = 15 * 1024;

    private const LIMITE_AUDIO_KB = 25 * 1024;

    public function index(Request $request): Response
    {
        $envios = Envio::de($request->user())->abertos()->latest('id')->get();

        return Inertia::render('envios/Index', [
            'envios' => $envios->map(fn (Envio $e) => $this->resumo($e)),
            'fila_parada' => $envios->contains(fn (Envio $e) => $e->status === Envio::PROCESSANDO && $e->created_at?->lt(now()->subMinutes(2))),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('envios/Create', [
            'limites' => ['foto' => self::LIMITE_FOTO_KB, 'audio' => self::LIMITE_AUDIO_KB],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $pessoas = User::pluck('id')->all();
        $foto = $request->input('tipo') === 'foto';

        $dados = $request->validate([
            'tipo' => ['required', Rule::in(['foto', 'audio'])],
            'arquivo' => $foto
                ? ['required', 'file', 'max:'.self::LIMITE_FOTO_KB, 'mimes:jpg,jpeg,png,webp']
                : ['required', 'file', 'max:'.self::LIMITE_AUDIO_KB, 'extensions:ogg,opus,oga,mp3,m4a,wav', 'mimetypes:audio/*,video/ogg,video/mp4,application/ogg'],
            'pago_por_id' => ['required', Rule::in($pessoas)],
            'divisao_padrao' => ['required', Rule::in(['repartido', ...array_map('strval', $pessoas)])],
        ], [
            'arquivo.mimes' => 'A foto precisa ser JPG, PNG ou WEBP.',
            'arquivo.extensions' => 'O áudio precisa ser OGG/OPUS (WhatsApp), MP3, M4A ou WAV.',
            'arquivo.mimetypes' => 'O arquivo enviado não parece ser um áudio.',
        ], ['arquivo' => $foto ? 'foto' : 'áudio']);

        $envio = Envio::create([
            'tipo' => $dados['tipo'],
            'status' => Envio::PROCESSANDO,
            'enviado_por_id' => $request->user()->id,
            'pago_por_id' => $dados['pago_por_id'],
            'dono_padrao_id' => $dados['divisao_padrao'] === 'repartido' ? null : (int) $dados['divisao_padrao'],
            'arquivo' => $request->file('arquivo')->store('envios', 'local'),
        ]);
        ProcessarEnvio::dispatch($envio);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Enviado. A leitura acontece em segundo plano.']);

        return to_route('envios.index');
    }

    /** @return array<string, mixed> */
    private function resumo(Envio $e): array
    {
        $d = $e->dados_extraidos ?? [];
        $itens = is_array($d['itens'] ?? null) ? $d['itens'] : [];

        return [
            'id' => $e->id,
            'tipo' => $e->tipo,
            'status' => $e->status,
            'erro' => $e->erro,
            'local' => $d['local'] ?? null,
            'data' => $d['data'] ?? null,
            'itens' => count($itens),
            'total' => round(array_sum(array_column($itens, 'preco_total')) - (float) ($d['desconto'] ?? 0), 2),
            'enviado_em' => $e->created_at?->toIso8601String(),
        ];
    }

    public function destroy(Request $request, Envio $envio): RedirectResponse
    {
        abort_unless($envio->enviado_por_id === $request->user()->id && $envio->status !== Envio::CONCLUIDO, 404);

        if ($envio->arquivo) {
            Storage::disk('local')->delete($envio->arquivo);
        }
        $envio->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Envio descartado.']);

        return back();
    }
}
