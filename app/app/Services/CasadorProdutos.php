<?php

namespace App\Services;

use App\Models\ItemCompra;
use App\Models\Produto;
use App\Models\ProdutoAlias;

/**
 * Acha o produto cadastrado que corresponde à descrição de um item de nota ("SALS HOT DOG SADIA 500G"),
 * e aprende o nome alternativo quando a compra é confirmada.
 */
class CasadorProdutos
{
    /** Pontuação mínima (0 a 1) para sugerir um produto existente. */
    public const LIMITE = 0.6;

    /** Palavras que não ajudam a identificar o produto. */
    private const IGNORAR = [
        'de', 'da', 'do', 'das', 'dos', 'com', 'sem', 'e', 'em', 'para', 'p',
        'tipo', 'tp', 'un', 'und', 'unid', 'unidade', 'kg', 'g', 'gr', 'grs', 'mg', 'ml', 'l', 'lt', 'lts', 'litro',
        'pct', 'pc', 'pac', 'cx', 'caixa', 'fd', 'emb', 'bdj', 'bandeja', 'vd', 'pet', 'lata', 'lta', 'gf', 'garrafa',
    ];

    /** @var list<array{id: int, nome: string, categoria_id: int, usos: int, variantes: list<non-empty-list<string>>}>|null */
    private ?array $indice = null;

    /** @var array<string, int>|null nome normalizado => id */
    private ?array $porNome = null;

    /**
     * certo: casou por nome ou alias idêntico; senão é só sugestão.
     * categoria_id: a do produto mais parecido, mesmo abaixo do limite (para sugerir num produto novo).
     *
     * @return array{produto_id: int|null, nome: string|null, certo: bool, categoria_id: int|null}
     */
    public function casar(string $descricao): array
    {
        $nada = ['produto_id' => null, 'nome' => null, 'certo' => false, 'categoria_id' => null];
        $chave = EnvioService::normalizar($descricao);
        if ($chave === '') {
            return $nada;
        }

        $id = ProdutoAlias::where('alias', $chave)->value('produto_id');
        $this->porNome ??= Produto::pluck('id', 'nome')->mapWithKeys(fn ($id, $nome) => [EnvioService::normalizar($nome) => $id])->all();
        $id ??= $this->porNome[$chave] ?? null;
        if ($id && ($produto = Produto::whereKey($id)->first())) {
            return ['produto_id' => $produto->id, 'nome' => $produto->nome, 'certo' => true, 'categoria_id' => $produto->categoria_id];
        }

        $palavras = self::palavras($chave);
        if ($palavras === []) {
            return $nada;
        }

        $melhor = null;
        $melhorChave = null;
        foreach ($this->indice() as $p) {
            $pontos = 0.0;
            $tamanho = 0;
            foreach ($p['variantes'] as $variante) {
                $v = self::pontuar($palavras, $variante);
                if ($v > $pontos) {
                    [$pontos, $tamanho] = [$v, count($variante)];
                }
            }
            // Desempate: mais pontos, depois o nome mais específico, depois o mais comprado.
            $ordem = [round($pontos, 4), $tamanho, $p['usos']];
            if ($pontos > 0 && ($melhorChave === null || $ordem > $melhorChave)) {
                [$melhor, $melhorChave] = [$p, $ordem];
            }
        }

        if ($melhor === null) {
            return $nada;
        }
        if ($melhorChave[0] < self::LIMITE) {
            return [...$nada, 'categoria_id' => $melhor['categoria_id']];
        }

        return ['produto_id' => $melhor['id'], 'nome' => $melhor['nome'], 'certo' => false, 'categoria_id' => $melhor['categoria_id']];
    }

    /** Guarda a descrição da nota como nome alternativo do produto escolhido na revisão. */
    public function aprender(string $descricao, int $produtoId): void
    {
        $chave = mb_substr(EnvioService::normalizar($descricao), 0, 255);
        $nome = Produto::whereKey($produtoId)->value('nome');
        if ($chave === '' || $nome === null || $chave === EnvioService::normalizar($nome)) {
            return;
        }

        ProdutoAlias::updateOrCreate(['alias' => $chave], ['produto_id' => $produtoId]);
    }

    /** @return list<string> palavras úteis de um texto já normalizado (sem medidas, números e palavras vazias) */
    public static function palavras(string $normalizado): array
    {
        $partes = preg_split('/[^a-z0-9]+/', $normalizado, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(
            $partes,
            fn (string $w) => strlen($w) > 1 && ! preg_match('/\d/', $w) && ! in_array($w, self::IGNORAR, true),
        ));
    }

    /**
     * Quanto o nome do produto aparece na descrição (peso maior: "Salsicha" em "SALS HOT DOG SADIA")
     * e quanto da descrição o nome explica (peso menor: marca e detalhes não contam muito).
     *
     * @param  non-empty-list<string>  $descricao
     * @param  non-empty-list<string>  $produto
     */
    public static function pontuar(array $descricao, array $produto): float
    {
        $cobreProduto = 0.0;
        foreach ($produto as $p) {
            $cobreProduto += max(array_map(fn ($d) => self::parecida($d, $p), $descricao));
        }
        $cobreDescricao = 0.0;
        foreach ($descricao as $d) {
            $cobreDescricao += max(array_map(fn ($p) => self::parecida($d, $p), $produto));
        }

        $pontos = 0.75 * $cobreProduto / count($produto) + 0.25 * $cobreDescricao / count($descricao);
        if (self::parecida($descricao[0], $produto[0]) > 0) {
            $pontos += 0.05; // a nota costuma começar pelo tipo do produto
        }

        return min(1.0, $pontos);
    }

    /** Semelhança entre uma palavra da nota e uma do produto: igual, abreviada ("sals" → "salsicha") ou com erro pequeno. */
    private static function parecida(string $nota, string $produto): float
    {
        if ($nota === $produto) {
            return 1.0;
        }
        if (strlen($nota) >= 3 && str_starts_with($produto, $nota)) {
            return 0.9;
        }
        $maior = max(strlen($nota), strlen($produto));
        if ($maior >= 4) {
            $razao = 1 - levenshtein($nota, $produto) / $maior;
            if ($razao >= 0.8) {
                return $razao;
            }
        }

        return 0.0;
    }

    /** @return list<array{id: int, nome: string, categoria_id: int, usos: int, variantes: list<non-empty-list<string>>}> */
    private function indice(): array
    {
        if ($this->indice !== null) {
            return $this->indice;
        }

        $usos = ItemCompra::groupBy('produto_id')->selectRaw('produto_id, count(*) as n')->pluck('n', 'produto_id');

        return $this->indice = array_values(Produto::with('aliases:id,produto_id,alias')->get(['id', 'nome', 'categoria_id'])
            ->map(fn (Produto $p) => [
                'id' => $p->id,
                'nome' => $p->nome,
                'categoria_id' => $p->categoria_id,
                'usos' => (int) ($usos[$p->id] ?? 0),
                'variantes' => array_values(array_filter(array_map(
                    fn (string $t) => self::palavras(EnvioService::normalizar($t)),
                    [$p->nome, ...$p->aliases->pluck('alias')->all()],
                ))),
            ])->all());
    }
}
