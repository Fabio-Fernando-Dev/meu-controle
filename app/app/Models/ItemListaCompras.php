<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Item da lista de compras: `user_id` nulo = lista da casa (os dois veem);
 * preenchido = item pessoal, só o dono vê (ver DESIGN.md, seção 7).
 */
class ItemListaCompras extends Model
{
    protected $table = 'lista_compras';

    protected $guarded = ['id', 'lista'];

    protected function casts(): array
    {
        return [
            'quantidade' => 'decimal:4',
        ];
    }

    /**
     * Lista da casa + itens pessoais da pessoa.
     *
     * @param  Builder<ItemListaCompras>  $query
     * @return Builder<ItemListaCompras>
     */
    public static function scopeVisivelPara(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('user_id')->orWhere('user_id', $user->id));
    }

    /**
     * Uma lista só: a da casa (`$dono` nulo) ou a pessoal de `$dono`.
     *
     * @param  Builder<ItemListaCompras>  $query
     * @return Builder<ItemListaCompras>
     */
    public static function scopeDaLista(Builder $query, ?int $dono): Builder
    {
        return $dono === null ? $query->whereNull('user_id') : $query->where('user_id', $dono);
    }

    public function ehDaCasa(): bool
    {
        return $this->user_id === null;
    }

    public function vistoPor(User $user): bool
    {
        return $this->user_id === null || $this->user_id === $user->id;
    }

    /** @return BelongsTo<Produto, $this> */
    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
