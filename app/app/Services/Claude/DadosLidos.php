<?php

namespace App\Services\Claude;

use App\Exceptions\FalhaLeitura;
use App\Models\Categoria;
use App\Models\UsoApi;
use App\Services\Nfce\ChaveNfce;

/** Esquema, registro de custo e validação comuns à leitura da foto e do áudio pelo Claude. */
final class DadosLidos
{
    /** @return list<string> */
    public static function categorias(): array
    {
        return array_values(array_filter(Categoria::orderBy('nome')->pluck('nome')->all(), 'is_string'));
    }

    /**
     * Registra o custo da chamada e devolve o JSON da resposta.
     *
     * @return array<mixed>
     */
    public static function decodificar(RespostaClaude $resposta, string $tipo, ?int $userId): array
    {
        UsoApi::create([
            'user_id' => $userId,
            'tipo' => $tipo,
            'modelo' => $resposta->modelo,
            'tokens_entrada' => $resposta->tokensEntrada,
            'tokens_saida' => $resposta->tokensSaida,
            'custo_usd' => $resposta->custoUsd(),
        ]);

        if ($resposta->motivoParada === 'refusal') {
            throw new FalhaLeitura('O Claude recusou ler '.($tipo === 'foto' ? 'esta imagem.' : 'este áudio.'));
        }
        if ($resposta->motivoParada === 'max_tokens') {
            throw new FalhaLeitura('A resposta do Claude ficou incompleta (compra longa demais).');
        }

        $d = json_decode($resposta->texto, true);
        if (! is_array($d)) {
            throw new FalhaLeitura('A resposta do Claude veio em formato inesperado.');
        }

        return $d;
    }

    /**
     * @param  array<mixed>  $d  resposta do Claude no formato de esquema()
     * @param  string  $onde  "nesta foto" / "neste áudio", para as mensagens
     * @param  bool  $precoOpcional  item sem preço entra com 0 e aviso (áudio); senão é ignorado (foto)
     * @return array<string, mixed> formato de envios.dados_extraidos
     */
    public static function validar(array $d, string $onde, bool $precoOpcional = false): array
    {
        $itens = [];
        $semPreco = [];
        foreach (is_array($d['itens'] ?? null) ? $d['itens'] : [] as $i) {
            if (! is_array($i) || trim((string) ($i['descricao'] ?? '')) === '') {
                continue;
            }
            $temPreco = is_numeric($i['preco_total'] ?? null);
            if (! $temPreco && ! $precoOpcional) {
                continue;
            }
            $descricao = trim((string) $i['descricao']);
            if (! $temPreco) {
                $semPreco[] = $descricao;
            }
            $itens[] = [
                'descricao' => $descricao,
                'quantidade' => is_numeric($i['quantidade'] ?? null) && $i['quantidade'] > 0 ? (float) $i['quantidade'] : 1.0,
                'unidade' => in_array($i['unidade'] ?? null, ['unid', 'kg', 'l', 'm'], true) ? $i['unidade'] : 'unid',
                'preco_total' => $temPreco ? round((float) $i['preco_total'], 2) : 0.0,
                'categoria' => is_string($i['categoria'] ?? null) && trim($i['categoria']) !== '' ? trim($i['categoria']) : null,
            ];
        }

        if (($d['legivel'] ?? true) === false || $itens === []) {
            $obs = is_string($d['observacao'] ?? null) ? ' '.$d['observacao'] : '';

            throw new FalhaLeitura("O Claude não conseguiu ler os itens {$onde}.".$obs);
        }

        $avisos = [];
        if ($semPreco !== []) {
            $avisos[] = 'Sem preço: '.implode(', ', $semPreco).'. Complete na revisão.';
        }

        $chave = (string) preg_replace('/\D/', '', (string) ($d['chave_nfce'] ?? ''));
        if ($chave !== '' && ! ChaveNfce::valida($chave)) {
            $avisos[] = "A chave da NFC-e lida {$onde} não confere e foi descartada.";
            $chave = '';
        }
        $cnpj = (string) preg_replace('/\D/', '', (string) ($d['cnpj'] ?? ''));
        if ($chave !== '') {
            $cnpj = substr($chave, 6, 14); // a chave já traz o CNPJ do emitente
        }

        $data = is_string($d['data'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d['data']) && strtotime($d['data']) ? $d['data'] : null;
        $desconto = is_numeric($d['desconto'] ?? null) ? round(abs((float) $d['desconto']), 2) : 0.0;

        if (is_numeric($d['total'] ?? null) && $semPreco === []) {
            $soma = round(array_sum(array_column($itens, 'preco_total')) - $desconto, 2);
            if (abs($soma - (float) $d['total']) > 0.05) {
                $avisos[] = sprintf(
                    'A soma dos itens menos o desconto (R$ %s) não bate com o total da nota (R$ %s); confira.',
                    number_format($soma, 2, ',', '.'),
                    number_format((float) $d['total'], 2, ',', '.'),
                );
            }
        }
        if (is_string($d['observacao'] ?? null) && trim($d['observacao']) !== '') {
            $avisos[] = trim($d['observacao']);
        }

        return [
            'fonte' => 'claude',
            'chave_nfce' => $chave ?: null,
            'cnpj' => strlen($cnpj) === 14 ? $cnpj : null,
            'local' => is_string($d['local'] ?? null) && trim($d['local']) !== '' ? trim($d['local']) : null,
            'data' => $data,
            'desconto' => $desconto,
            'itens' => $itens,
            'avisos' => $avisos,
        ];
    }

    /**
     * @param  list<string>  $categorias  nomes das categorias cadastradas, para sugerir a de cada item
     * @return array<string, mixed> JSON Schema da resposta
     */
    public static function esquema(array $categorias = []): array
    {
        $texto = ['type' => ['string', 'null']];
        $categoria = $categorias === [] ? $texto : ['type' => ['string', 'null'], 'enum' => [...$categorias, null]];
        $numero = ['type' => ['number', 'null']];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['legivel', 'local', 'cnpj', 'data', 'chave_nfce', 'itens', 'desconto', 'total', 'observacao'],
            'properties' => [
                'legivel' => ['type' => 'boolean'],
                'local' => $texto,
                'cnpj' => $texto,
                'data' => $texto,
                'chave_nfce' => $texto,
                'itens' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['descricao', 'quantidade', 'unidade', 'preco_total', 'categoria'],
                        'properties' => [
                            'descricao' => ['type' => 'string'],
                            'quantidade' => ['type' => 'number'],
                            'unidade' => ['type' => 'string', 'enum' => ['unid', 'kg', 'l', 'm']],
                            'preco_total' => $numero,
                            'categoria' => $categoria,
                        ],
                    ],
                ],
                'desconto' => $numero,
                'total' => $numero,
                'observacao' => $texto,
            ],
        ];
    }
}
