<?php

namespace App\Http\Controllers;

use App\Models\ItemCompra;
use App\Models\ItemListaCompras;
use App\Models\Produto;
use App\Services\ListaComprasService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/** Lista de compras: lista da casa (os dois) + itens pessoais (só o dono). DESIGN.md, seção 7. */
class ListaComprasController extends Controller
{
    public function __construct(private ListaComprasService $lista) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $usos = ItemCompra::visiveisPara($user)
            ->groupBy('itens_compra.produto_id')
            ->selectRaw('itens_compra.produto_id, count(*) as usos')
            ->pluck('usos', 'produto_id');

        return Inertia::render('lista/Index', [
            'itens' => $this->lista->itensPara($user),
            'sugestoes' => $this->lista->sugestoes($user),
            'produtos' => Produto::where('entra_na_lista', true)
                ->with('aliases:id,produto_id,alias')->orderBy('nome')
                ->get(['id', 'nome', 'unidade'])
                ->map(fn (Produto $p) => [
                    'id' => $p->id,
                    'nome' => $p->nome,
                    'unidade' => $p->unidade,
                    'aliases' => $p->aliases->pluck('alias'),
                    'usos' => (int) ($usos[$p->id] ?? 0),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'produto_id' => ['required', 'integer', 'exists:produtos,id'],
            'quantidade' => ['nullable', 'numeric', 'gt:0', 'max:99999'],
            'pessoal' => ['boolean'],
        ], [], ['produto_id' => 'produto']);

        $item = $this->lista->adicionar(
            $request->user(),
            Produto::findOrFail($dados['produto_id']),
            isset($dados['quantidade']) ? (float) $dados['quantidade'] : null,
            (bool) ($dados['pessoal'] ?? false),
        );
        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$item->produto->nome}\" adicionado à lista."]);

        return to_route('lista.index');
    }

    /** PDF A4: lista da casa + itens pessoais de quem gera, por categoria (DESIGN.md, seção 7). */
    public function pdf(Request $request): HttpResponse
    {
        $dados = $this->lista->dadosPdf($request->user());

        return Pdf::loadView('lista.pdf', $dados)->setPaper('a4')
            ->stream('lista-de-compras-'.$dados['geradaEm']->format('Y-m-d').'.pdf');
    }

    /** "Adicionar" (uma) ou "Adicionar todas": quantidade e lista vêm da sugestão recalculada. */
    public function sugestoes(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'produto_ids' => ['required', 'array', 'min:1'],
            'produto_ids.*' => ['integer'],
        ]);

        $n = $this->lista->adicionarSugestoes($request->user(), array_map('intval', $dados['produto_ids']));
        Inertia::flash('toast', ['type' => 'success', 'message' => match ($n) {
            0 => 'Nenhuma sugestão adicionada (a lista já mudou).',
            1 => '1 sugestão adicionada à lista.',
            default => "{$n} sugestões adicionadas à lista.",
        }]);

        return to_route('lista.index');
    }

    public function update(Request $request, ItemListaCompras $item): RedirectResponse
    {
        $dados = $request->validate(['quantidade' => ['nullable', 'numeric', 'gt:0', 'max:99999']]);
        $this->lista->mudarQuantidade($request->user(), $item, isset($dados['quantidade']) ? (float) $dados['quantidade'] : null);

        return to_route('lista.index');
    }

    public function destroy(Request $request, ItemListaCompras $item): RedirectResponse
    {
        $this->lista->remover($request->user(), $item);

        return to_route('lista.index');
    }
}
