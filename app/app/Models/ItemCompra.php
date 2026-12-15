<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItemCompra extends Model
{
    protected $table = 'itens_compra';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'quant_embalagem' => 'decimal:4',
            'num_embalagens' => 'decimal:3',
            'preco_embalagem' => 'decimal:2',
            'preco_unitario' => 'decimal:4',
            'preco_total' => 'decimal:2',
            'desconto' => 'decimal:4',
            'juros' => 'decimal:4',
            'divisao_congelada' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Mantém os campos derivados em dia (ver DESIGN.md, 4. Itens e preços).
        static::saving(function (ItemCompra $item) {
            [$item->preco_unitario, $item->preco_total] = self::derivados(
                (float) $item->quant_embalagem, (float) $item->num_embalagens, (float) $item->preco_embalagem
            );
        });
    }

    /** @return array{0: float|null, 1: float} [preço unitário, preço total] */
    public static function derivados(float $quantEmbalagem, float $numEmbalagens, float $precoEmbalagem): array
    {
        return [
            $quantEmbalagem > 0 ? round($precoEmbalagem / $quantEmbalagem, 4) : null,
            round($precoEmbalagem * $numEmbalagens, 2),
        ];
    }

    /** Valor efetivamente gasto: à vista − desconto + juros. */
    public function valorEfetivo(): float
    {
        return (float) $this->preco_total - (float) $this->desconto + (float) $this->juros;
    }

    /** Item da casa: repartido, de quem não pagou, ou com divisão congelada. */
    public function ehDaCasa(int $pagadorId): bool
    {
        return $this->dono_id === null || $this->divisao_congelada !== null || $this->dono_id !== $pagadorId;
    }

    /**
     * Mesmo critério de ehDaCasa() em SQL (precisa da tabela compras na consulta externa).
     *
     * @param  Builder<ItemCompra>  $query
     * @return Builder<ItemCompra>
     */
    public static function scopeDaCasa(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('itens_compra.dono_id')
            ->orWhereNotNull('itens_compra.divisao_congelada')
            ->orWhereColumn('itens_compra.dono_id', '<>', 'compras.pago_por_id'));
    }

    /**
     * Itens de compras confirmadas que a pessoa vê (já com a tabela compras na consulta).
     *
     * @return Builder<ItemCompra>
     */
    public static function visiveisPara(User $user): Builder
    {
        return self::query()
            ->join('compras', 'compras.id', '=', 'itens_compra.compra_id')
            ->where('compras.status', 'confirmada')
            ->where(fn (Builder $q) => $q->where('compras.pago_por_id', $user->id)->orWhere(fn ($c) => self::scopeDaCasa($c)));
    }

    /** Parte de uma pessoa no valor efetivo do item. */
    public function partePara(int $pessoaId): float
    {
        if ($this->divisao_congelada !== null) {
            return (float) ($this->divisao_congelada[$pessoaId] ?? 0);
        }

        if ($this->dono_id === null) {
            return $this->valorEfetivo() / 2;
        }

        return $this->dono_id === $pessoaId ? $this->valorEfetivo() : 0.0;
    }

    /** @return BelongsTo<Compra, $this> */
    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    /** @return BelongsTo<Produto, $this> */
    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    /** @return BelongsTo<User, $this> */
    public function dono(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dono_id');
    }
}
