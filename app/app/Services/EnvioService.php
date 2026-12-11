<?php

namespace App\Services;

use App\Http\Requests\CompraRequest;
use App\Models\Categoria;
use App\Models\Envio;
use App\Models\Local;
use App\Models\LocalCnpj;
use App\Models\Produto;
use Illuminate\Support\Str;

/** Transforma o que foi lido de um envio no formulário de nova compra preenchido. */
class EnvioService
{
    /** @var array<string, int>|null nome normalizado => id */
    private ?array $categoriasPorNome = null;

    public function __construct(private CasadorProdutos $casador) {}

    /** @return array<string, mixed> mesmo formato de "inicial" em compras/Form.vue */
    public function inicial(Envio $envio): array
    {
        $d = $envio->dados_extraidos ?? [];
        $divisao = $envio->dono_padrao_id ? (string) $envio->dono_padrao_id : 'repartido';
        $local = $this->local($d['local'] ?? null, $d['cnpj'] ?? null);
        $hoje = now()->toDateString();

        return [
            'data' => isset($d['data']) ? min($d['data'], $hoje) : $hoje,
            'local_id' => $local?->id,
            'local_nome' => $local ? $local->nome : (string) ($d['local'] ?? ''),
            'pago_por_id' => $envio->pago_por_id ?? $envio->enviado_por_id,
            'divisao_padrao' => $divisao,
            'parcelas_total' => null,
            'valor_total_parcelado' => null,
            'desconto' => round((float) ($d['desconto'] ?? 0), 2),
            'observacao' => null,
            'itens' => array_map(function (array $i) use ($divisao) {
                $descricao = trim((string) ($i['descricao'] ?? ''));
                // Assinatura: o produto já é conhecido; senão, busca pelo texto.
                $p = is_int($i['produto_id'] ?? null) ? Produto::whereKey($i['produto_id'])->first() : null;
                $casado = $p
                    ? ['produto_id' => $p->id, 'nome' => $p->nome, 'certo' => true, 'categoria_id' => $p->categoria_id]
                    : $this->casador->casar($descricao);

                return [
                    'id' => null,
                    'produto_id' => $casado['produto_id'],
                    'produto_texto' => $casado['nome'] ?? $this->nomeNovo($descricao),
                    'novo_produto' => $casado['produto_id'] ? null : [
                        'nome' => $this->nomeNovo($descricao),
                        'categoria_id' => $this->categoria($i['categoria'] ?? null) ?? $casado['categoria_id'],
                        'unidade' => in_array($i['unidade'] ?? null, CompraRequest::UNIDADES, true) ? $i['unidade'] : 'unid',
                    ],
                    'descricao_original' => $descricao !== '' ? $descricao : null,
                    'sugerido' => $casado['produto_id'] !== null && ! $casado['certo'],
                    'quant_embalagem' => (float) (($i['quantidade'] ?? 0) ?: 1),
                    'num_embalagens' => 1,
                    'preco_embalagem' => round((float) ($i['preco_total'] ?? 0), 2),
                    'divisao' => $divisao,
                    'observacao' => null,
                ];
            }, is_array($d['itens'] ?? null) ? $d['itens'] : []),
        ];
    }

    public static function normalizar(string $texto): string
    {
        return Str::of($texto)->ascii()->lower()->squish()->toString();
    }

    /** Descrição em maiúsculas (como vem da SEFAZ) vira "Arroz tipo 1 5kg". */
    private function nomeNovo(string $descricao): string
    {
        return $descricao !== '' && mb_strtoupper($descricao) === $descricao ? Str::ucfirst(mb_strtolower($descricao)) : $descricao;
    }

    /** Categoria sugerida pelo Claude, pelo nome. */
    private function categoria(mixed $nome): ?int
    {
        if (! is_string($nome) || trim($nome) === '') {
            return null;
        }
        $this->categoriasPorNome ??= Categoria::pluck('id', 'nome')->mapWithKeys(fn ($id, $n) => [self::normalizar($n) => $id])->all();

        return $this->categoriasPorNome[self::normalizar($nome)] ?? null;
    }

    /** Primeiro pelo CNPJ já aprendido; senão pelo mesmo nome. */
    private function local(?string $nome, mixed $cnpj = null): ?Local
    {
        if (is_string($cnpj) && $cnpj !== '') {
            $local = LocalCnpj::where('cnpj', $cnpj)->first()?->local;
            if ($local) {
                return $local;
            }
        }

        $chave = self::normalizar((string) $nome);

        return $chave === '' ? null : Local::all(['id', 'nome'])->first(fn (Local $l) => self::normalizar($l->nome) === $chave);
    }
}
