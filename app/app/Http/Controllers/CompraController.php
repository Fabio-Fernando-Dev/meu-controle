<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompraRequest;
use App\Models\Categoria;
use App\Models\Compra;
use App\Models\Envio;
use App\Models\ItemCompra;
use App\Models\Local;
use App\Models\LocalCnpj;
use App\Models\Pendencia;
use App\Models\Produto;
use App\Models\User;
use App\Services\CasadorProdutos;
use App\Services\CompraApresentador;
use App\Services\CompraService;
use App\Services\EnvioService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CompraController extends Controller
{
    public function __construct(private CompraService $compras) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $filtros = $request->only(['mes', 'busca', 'pago_por', 'tipo']);

        $base = Compra::visivelPara($user)
            ->when($filtros['mes'] ?? null, function (Builder $q, string $mes) {
                [$ano, $m] = array_map('intval', explode('-', $mes.'-0'));
                $q->whereYear('data', $ano)->whereMonth('data', $m);
            })
            ->when($filtros['pago_por'] ?? null, fn (Builder $q, $id) => $q->where('pago_por_id', $id))
            ->when(($filtros['tipo'] ?? null) === 'casa', fn (Builder $q) => $q->whereHas('itens', fn ($i) => ItemCompra::scopeDaCasa($i)))
            ->when(($filtros['tipo'] ?? null) === 'pessoal', fn (Builder $q) => $q
                ->where('pago_por_id', $user->id)
                ->whereDoesntHave('itens', fn ($i) => ItemCompra::scopeDaCasa($i)))
            ->when($filtros['busca'] ?? null, function (Builder $q, string $busca) use ($user) {
                $like = '%'.$busca.'%';
                $q->where(fn (Builder $w) => $w
                    ->whereHas('local', fn ($l) => $l->where('nome', 'like', $like))
                    ->orWhereHas('itens', fn ($i) => $i
                        ->whereHas('produto', fn ($p) => $p->where('nome', 'like', $like))
                        ->where(fn ($v) => $v->where('compras.pago_por_id', $user->id)->orWhere(fn ($c) => ItemCompra::scopeDaCasa($c)))));
            });

        $total = ItemCompra::query()
            ->join('compras', 'compras.id', '=', 'itens_compra.compra_id')
            ->whereIn('compras.id', (clone $base)->select('compras.id'))
            ->where(fn ($v) => $v->where('compras.pago_por_id', $user->id)->orWhere(fn ($c) => ItemCompra::scopeDaCasa($c)))
            ->sum(DB::raw('itens_compra.preco_total - itens_compra.desconto + itens_compra.juros'));

        return Inertia::render('compras/Index', [
            'compras' => (clone $base)
                ->with(['itens', 'local', 'pagoPor'])
                ->orderByDesc('data')->orderByDesc('id')
                ->paginate(30)->withQueryString()
                ->through(fn (Compra $c) => CompraApresentador::resumo($c, $user)),
            'total' => round((float) $total, 2),
            'filtros' => $filtros,
        ]);
    }

    public function create(Request $request): Response
    {
        $pendencia = $request->integer('pendencia') ? Pendencia::find($request->integer('pendencia')) : null;
        if ($pendencia) {
            abort_unless($this->pendenciaAberta($pendencia, $request->user()), 404);
        }
        $envio = $request->integer('envio') ? Envio::find($request->integer('envio')) : null;
        if ($envio) {
            abort_unless($envio->podeRevisar($request->user()), 404);
        }

        return Inertia::render('compras/Form', $this->cadastros($request->user()) + [
            'compra' => null,
            'inicial' => match (true) {
                (bool) $pendencia => $this->inicialDaPendencia($pendencia, $request->user()),
                (bool) $envio => app(EnvioService::class)->inicial($envio),
                default => null,
            },
            'pendencia' => $pendencia ? ['id' => $pendencia->id, 'mensagem' => $pendencia->mensagem] : null,
            'envio' => $envio ? [
                'id' => $envio->id,
                'tipo' => $envio->tipo,
                'fonte' => $envio->dados_extraidos['fonte'] ?? null,
                'avisos' => array_values(array_filter((array) ($envio->dados_extraidos['avisos'] ?? []), 'is_string')),
                'transcricao' => $envio->dados_extraidos['transcricao'] ?? null,
            ] : null,
        ]);
    }

    public function store(CompraRequest $request): RedirectResponse
    {
        $pendencia = $request->validated('pendencia_id') ? Pendencia::find($request->validated('pendencia_id')) : null;
        abort_if($pendencia && ! $this->pendenciaAberta($pendencia, $request->user()), 404);
        $envio = $request->integer('envio_id') ? Envio::find($request->integer('envio_id')) : null;
        abort_if($envio && ! $envio->podeRevisar($request->user()), 404);
        if ($envio?->chave_nfce && Compra::where('chave_nfce', $envio->chave_nfce)->exists()) {
            throw ValidationException::withMessages(['envio_id' => 'Esta nota (chave da NFC-e) já foi lançada.']);
        }

        $compra = DB::transaction(function () use ($request, $pendencia, $envio) {
            $compra = $this->compras->salvar($request->validated(), $request->user());
            $pendencia?->resolver($request->user(), 'lancada');
            if ($envio) {
                $compra->update(['origem' => $envio->tipo, 'chave_nfce' => $envio->chave_nfce]);
                $envio->update(['status' => Envio::CONCLUIDO, 'compra_id' => $compra->id]);
                // Aprende o CNPJ do estabelecimento para as próximas notas.
                $cnpj = $envio->dados_extraidos['cnpj'] ?? null;
                if (is_string($cnpj) && $cnpj !== '' && $compra->local_id) {
                    LocalCnpj::updateOrCreate(['cnpj' => $cnpj], ['local_id' => $compra->local_id]);
                }
            }
            // Aprende a descrição da nota como nome alternativo do produto escolhido em cada item.
            $produtos = $compra->itens()->orderBy('id')->pluck('produto_id')->all();
            foreach (array_values($request->validated('itens')) as $k => $item) {
                if (is_string($item['descricao_original'] ?? null) && isset($produtos[$k])) {
                    app(CasadorProdutos::class)->aprender($item['descricao_original'], (int) $produtos[$k]);
                }
            }

            return $compra;
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => $pendencia ? 'Compra salva e pendência resolvida.' : 'Compra salva.']);

        return match (true) {
            (bool) $pendencia => to_route('pendencias.index'),
            $envio && Envio::de($request->user())->where('status', Envio::AGUARDANDO_REVISAO)->exists() => to_route('envios.index'),
            default => to_route('compras.show', $compra),
        };
    }

    public function show(Request $request, Compra $compra): Response
    {
        $user = $request->user();
        $compra->load(['itens.produto.categoria', 'local', 'pagoPor', 'criadoPor', 'parcelas']);
        abort_unless($compra->pago_por_id === $user->id || ! $compra->ehPessoal(), 404);

        $itens = $compra->itensVisiveisPara($user);
        $pessoas = User::orderBy('id')->get(['id', 'name']);

        return Inertia::render('compras/Show', [
            'compra' => [
                ...CompraApresentador::resumo($compra, $user),
                'valor_total_parcelado' => $compra->valor_total_parcelado,
                'observacao' => $compra->observacao,
                'criado_por' => $compra->criadoPor?->name,
                'itens_lista' => $itens->map(fn (ItemCompra $i) => [
                    'id' => $i->id,
                    'produto' => $i->produto?->nome,
                    'categoria' => $i->produto?->categoria?->nome,
                    'unidade' => $i->produto?->unidade,
                    'quant_embalagem' => (float) $i->quant_embalagem,
                    'num_embalagens' => (float) $i->num_embalagens,
                    'preco_embalagem' => (float) $i->preco_embalagem,
                    'preco_unitario' => $i->preco_unitario !== null ? (float) $i->preco_unitario : null,
                    'preco_total' => (float) $i->preco_total,
                    'desconto' => (float) $i->desconto,
                    'juros' => (float) $i->juros,
                    'divisao' => CompraApresentador::divisao($i),
                    'observacao' => $i->observacao,
                ]),
                'partes' => $pessoas->map(fn (User $p) => [
                    'nome' => $p->name,
                    'valor' => round($itens->sum(fn (ItemCompra $i) => $i->partePara($p->id)), 2),
                ]),
                'parcelas' => $compra->parcelas->map(fn ($p) => [
                    'numero' => $p->numero,
                    'vencimento' => $p->vencimento->toDateString(),
                    'valor' => (float) $p->valor,
                ]),
                'pode_editar' => $compra->podeEditar($user),
            ],
            'historico' => CompraApresentador::historico($compra, $user),
        ]);
    }

    public function edit(Request $request, Compra $compra): Response
    {
        $compra->load(['itens', 'local']);
        abort_unless($compra->podeEditar($request->user()), 403);

        return Inertia::render('compras/Form', $this->cadastros($request->user()) + [
            'inicial' => null,
            'pendencia' => null,
            'envio' => null,
            'compra' => [
                'id' => $compra->id,
                'data' => $compra->data->toDateString(),
                'local_id' => $compra->local_id,
                'local_nome' => $compra->local?->nome ?? '',
                'pago_por_id' => $compra->pago_por_id,
                'divisao_padrao' => $compra->dono_padrao_id ? (string) $compra->dono_padrao_id : 'repartido',
                'parcelas_total' => $compra->parcelas_total,
                'valor_total_parcelado' => $compra->valor_total_parcelado !== null ? (float) $compra->valor_total_parcelado : null,
                'desconto' => round((float) $compra->itens->sum('desconto'), 2),
                'observacao' => $compra->observacao,
                'itens' => $compra->itens->map(fn (ItemCompra $i) => [
                    'id' => $i->id,
                    'produto_id' => $i->produto_id,
                    'quant_embalagem' => (float) $i->quant_embalagem,
                    'num_embalagens' => (float) $i->num_embalagens,
                    'preco_embalagem' => (float) $i->preco_embalagem,
                    'divisao' => CompraApresentador::divisao($i),
                    'observacao' => $i->observacao,
                ]),
            ],
        ]);
    }

    public function update(CompraRequest $request, Compra $compra): RedirectResponse
    {
        $compra->load('itens');
        abort_unless($compra->podeEditar($request->user()), 403);

        $this->compras->salvar($request->validated(), $request->user(), $compra);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Compra atualizada.']);

        return to_route('compras.show', $compra);
    }

    public function destroy(Request $request, Compra $compra): RedirectResponse
    {
        $compra->load('itens');
        abort_unless($compra->podeEditar($request->user()), 403);

        $this->compras->excluir($compra);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Compra excluída.']);

        return to_route('compras.index');
    }

    private function pendenciaAberta(Pendencia $p, User $user): bool
    {
        return $p->resolvida_em === null && ($p->dono_id === null || $p->dono_id === $user->id);
    }

    /** Formulário preenchido com a linha da planilha guardada na pendência. */
    private function inicialDaPendencia(Pendencia $p, User $user): ?array
    {
        $d = $p->dados;
        $linha = match (true) {
            $p->tipo === 'parcelado_sem_compra' && isset($d['data']) => [
                'data' => $d['data'], 'local' => $d['local'], 'produto' => $d['produto'],
                'quant' => 1, 'total' => round($d['parcelas'] * $d['valor_parcela'], 2),
                'pagou' => null, 'divisao' => null, 'tipo' => null,
            ],
            $p->tipo === 'quase_duplicado' && isset($d['pessoal']) => $d['pessoal'],
            $p->tipo === 'linha_incompleta' => $d,
            default => null,
        };
        if ($linha === null) {
            return null;
        }

        $pessoas = User::pluck('id', 'name');
        $pagador = $pessoas[$linha['pagou'] ?? ''] ?? $p->dono_id ?? $user->id;
        $divisao = match (true) {
            ($linha['divisao'] ?? null) === 'Repartido' => 'repartido',
            isset($pessoas[$linha['divisao'] ?? '']) => (string) $pessoas[$linha['divisao']],
            $p->dono_id !== null => (string) $p->dono_id,
            default => 'repartido',
        };
        $produto = Produto::where('nome', $linha['produto'])->first();
        $local = Local::where('nome', $linha['local'] ?? '')->first();
        $parcelado = $p->tipo === 'parcelado_sem_compra';

        return [
            'data' => min($linha['data'], now()->toDateString()),
            'local_id' => $local?->id,
            'local_nome' => $local?->nome ?? (string) ($linha['local'] ?? ''),
            'pago_por_id' => $pagador,
            'divisao_padrao' => $divisao,
            'parcelas_total' => $parcelado ? $d['parcelas'] : null,
            'valor_total_parcelado' => $parcelado ? $linha['total'] : null,
            'desconto' => 0,
            'observacao' => "Lançada da pendência {$p->origem}",
            'itens' => [[
                'id' => null,
                'produto_id' => $produto?->id,
                'produto_texto' => $produto?->nome ?? $linha['produto'],
                'novo_produto' => $produto ? null : [
                    'nome' => $linha['produto'],
                    'categoria_id' => Categoria::where('nome', $linha['tipo'] ?? '')->value('id'),
                    'unidade' => 'unid',
                ],
                'quant_embalagem' => (float) ($linha['quant'] ?: 1),
                'num_embalagens' => 1,
                'preco_embalagem' => abs((float) $linha['total']),
                'divisao' => $divisao,
                'observacao' => null,
            ]],
        ];
    }

    /** Produtos, locais e categorias para o formulário, com uso e último preço visível. */
    private function cadastros(User $user): array
    {
        $visivel = fn ($q) => $q->where('compras.pago_por_id', $user->id)->orWhere(fn ($c) => ItemCompra::scopeDaCasa($c));

        $uso = ItemCompra::query()
            ->join('compras', 'compras.id', '=', 'itens_compra.compra_id')
            ->where($visivel)
            ->groupBy('produto_id')
            ->selectRaw('produto_id, count(*) as usos, max(itens_compra.id) as ultimo_id')
            ->get()->keyBy('produto_id');

        $ultimos = ItemCompra::whereIn('id', $uso->pluck('ultimo_id'))
            ->get(['id', 'produto_id', 'quant_embalagem', 'preco_embalagem'])->keyBy('produto_id');

        $usoLocais = Compra::visivelPara($user)->groupBy('local_id')->selectRaw('local_id, count(*) as usos')->pluck('usos', 'local_id');

        return [
            'produtos' => Produto::with('aliases:id,produto_id,alias')->orderBy('nome')
                ->get(['id', 'nome', 'categoria_id', 'unidade'])
                ->map(fn (Produto $p) => [
                    'id' => $p->id,
                    'nome' => $p->nome,
                    'categoria_id' => $p->categoria_id,
                    'unidade' => $p->unidade,
                    'aliases' => $p->aliases->pluck('alias'),
                    'usos' => (int) ($uso[$p->id]->usos ?? 0),
                    'ultimo' => isset($ultimos[$p->id]) ? [
                        'quant_embalagem' => (float) $ultimos[$p->id]->quant_embalagem,
                        'preco_embalagem' => (float) $ultimos[$p->id]->preco_embalagem,
                    ] : null,
                ]),
            'locais' => Local::orderBy('nome')->get(['id', 'nome'])
                ->map(fn (Local $l) => ['id' => $l->id, 'nome' => $l->nome, 'usos' => (int) ($usoLocais[$l->id] ?? 0)]),
            'categorias' => Categoria::orderBy('nome')->get(['id', 'nome']),
            'unidades' => CompraRequest::UNIDADES,
            'hoje' => now()->toDateString(),
        ];
    }
}
