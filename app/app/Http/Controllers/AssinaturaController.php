<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssinaturaRequest;
use App\Models\Assinatura;
use App\Models\Categoria;
use App\Models\Local;
use App\Models\Produto;
use App\Services\HistoricoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Mensalidades que geram todo mês um lançamento para revisar. */
class AssinaturaController extends Controller
{
    private const CAMPOS = ['produto_id', 'local_id', 'pago_por_id', 'dono_id', 'valor', 'dia_mes', 'inicio', 'ativa'];

    public function index(Request $request): Response
    {
        return Inertia::render('assinaturas/Index', [
            'assinaturas' => Assinatura::visivelPara($request->user())->with('produto:id,nome', 'local:id,nome')
                ->orderByDesc('ativa')->orderBy('dia_mes')->get()
                ->map(fn (Assinatura $a) => [
                    'id' => $a->id,
                    'produto_id' => $a->produto_id,
                    'produto' => $a->produto?->nome,
                    'local' => $a->local?->nome,
                    'pago_por_id' => $a->pago_por_id,
                    'divisao' => $a->dono_id ? (string) $a->dono_id : 'repartido',
                    'valor' => (float) $a->valor,
                    'dia_mes' => $a->dia_mes,
                    'inicio' => $a->inicio->toDateString(),
                    'ultimo_lancamento' => $a->ultimo_lancamento?->toDateString(),
                    'ativa' => $a->ativa,
                ]),
            'produtos' => Produto::with('aliases:id,produto_id,alias')->orderBy('nome')->get(['id', 'nome', 'categoria_id'])
                ->map(fn (Produto $p) => ['id' => $p->id, 'nome' => $p->nome, 'aliases' => $p->aliases->pluck('alias')]),
            'locais' => Local::orderBy('nome')->pluck('nome'),
            'categorias' => Categoria::orderBy('nome')->get(['id', 'nome']),
            'hoje' => now()->toDateString(),
        ]);
    }

    public function store(AssinaturaRequest $request): RedirectResponse
    {
        $a = Assinatura::create($this->dados($request));
        HistoricoService::registrar($a, 'criou', null, $a->only(self::CAMPOS));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Assinatura criada.']);

        return to_route('assinaturas.index');
    }

    public function update(AssinaturaRequest $request, Assinatura $assinatura): RedirectResponse
    {
        $this->autorizar($request, $assinatura);
        $antes = $assinatura->only(self::CAMPOS);
        $assinatura->update($this->dados($request));
        HistoricoService::registrar($assinatura, 'alterou', $antes, $assinatura->only(self::CAMPOS));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Assinatura atualizada.']);

        return to_route('assinaturas.index');
    }

    /** Encerra ou reativa (não há exclusão, para manter o histórico). */
    public function alternar(Request $request, Assinatura $assinatura): RedirectResponse
    {
        $this->autorizar($request, $assinatura);
        $antes = ['ativa' => $assinatura->ativa];
        $assinatura->update(['ativa' => ! $assinatura->ativa]);
        HistoricoService::registrar($assinatura, 'alterou', $antes, ['ativa' => $assinatura->ativa]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $assinatura->ativa ? 'Assinatura reativada.' : 'Assinatura encerrada.']);

        return to_route('assinaturas.index');
    }

    private function autorizar(Request $request, Assinatura $assinatura): void
    {
        abort_unless(Assinatura::visivelPara($request->user())->whereKey($assinatura->id)->exists(), 404);
    }

    /** @return array<string, mixed> */
    private function dados(AssinaturaRequest $request): array
    {
        $d = $request->validated();
        $produtoId = $d['produto_id'] ?? Produto::firstOrCreate(
            ['nome' => trim($d['novo_produto']['nome'])],
            ['categoria_id' => $d['novo_produto']['categoria_id'], 'unidade' => 'unid'],
        )->id;
        $local = trim((string) ($d['local_nome'] ?? ''));

        return [
            'produto_id' => $produtoId,
            'local_id' => $local === '' ? null : Local::firstOrCreate(['nome' => $local])->id,
            'pago_por_id' => (int) $d['pago_por_id'],
            'dono_id' => $d['divisao'] === 'repartido' ? null : (int) $d['divisao'],
            'valor' => round((float) $d['valor'], 2),
            'dia_mes' => (int) $d['dia_mes'],
            'inicio' => $d['inicio'],
        ];
    }
}
