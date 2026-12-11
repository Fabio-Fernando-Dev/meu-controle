<?php

namespace App\Services;

use App\Models\Compra;
use App\Models\ItemCompra;
use App\Models\User;

/** Monta os dados de compra que vão para as telas, respeitando o que cada pessoa pode ver. */
class CompraApresentador
{
    /** Linha de listagem: só itens visíveis entram na contagem e no total. */
    public static function resumo(Compra $compra, User $user): array
    {
        $itens = $compra->itensVisiveisPara($user);

        return [
            'id' => $compra->id,
            'data' => $compra->data->toDateString(),
            'local' => $compra->local?->nome,
            'pago_por' => $compra->pagoPor?->name,
            'pago_por_id' => $compra->pago_por_id,
            'itens' => $itens->count(),
            'total' => round($itens->sum(fn (ItemCompra $i) => $i->valorEfetivo()), 2),
            'minha_parte' => round($itens->sum(fn (ItemCompra $i) => $i->partePara($user->id)), 2),
            'parcelas_total' => $compra->parcelas_total,
            'pessoal' => $compra->ehPessoal(),
            'origem' => $compra->origem,
        ];
    }

    public static function divisao(ItemCompra $item): string
    {
        if ($item->divisao_congelada !== null) {
            return 'congelada';
        }

        return $item->dono_id === null ? 'repartido' : (string) $item->dono_id;
    }

    /** Histórico sem os itens pessoais de quem pagou, para o outro. */
    public static function historico(Compra $compra, User $user): array
    {
        $filtrar = fn (?array $r) => $r === null || $compra->pago_por_id === $user->id ? $r
            : [...$r, 'itens' => array_values(array_filter($r['itens'], fn ($i) => $i['casa']))];

        return $compra->historico()->with('user:id,name')->get()->map(fn ($h) => [
            'id' => $h->id,
            'quem' => $h->user?->name ?? 'Sistema',
            'acao' => $h->acao,
            'quando' => $h->created_at->toIso8601String(),
            'antes' => $filtrar($h->antes),
            'depois' => $filtrar($h->depois),
        ])->all();
    }
}
