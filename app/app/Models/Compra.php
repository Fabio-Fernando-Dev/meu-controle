<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;

class Compra extends Model
{
    protected $table = 'compras';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'valor_total_parcelado' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Local, $this> */
    public function local(): BelongsTo
    {
        return $this->belongsTo(Local::class);
    }

    /** @return BelongsTo<User, $this> */
    public function pagoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pago_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function donoPadrao(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dono_padrao_id');
    }

    /** @return BelongsTo<User, $this> */
    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'criado_por_id');
    }

    /** @return HasMany<ItemCompra, $this> */
    public function itens(): HasMany
    {
        return $this->hasMany(ItemCompra::class);
    }

    /** @return HasMany<Parcela, $this> */
    public function parcelas(): HasMany
    {
        return $this->hasMany(Parcela::class)->orderBy('numero');
    }

    /** @return MorphMany<HistoricoAlteracao, $this> */
    public function historico(): MorphMany
    {
        return $this->morphMany(HistoricoAlteracao::class, 'auditavel')->latest('id');
    }

    /**
     * Compras que a pessoa pode ver: as que ela pagou e as que têm algum item da casa
     * (ver DESIGN.md, 2. Usuários e permissões).
     *
     * @param  Builder<Compra>  $query
     */
    public function scopeVisivelPara(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q
            ->where('compras.pago_por_id', $user->id)
            ->orWhereHas('itens', fn (Builder $i) => ItemCompra::scopeDaCasa($i)));
    }

    /**
     * Itens que a pessoa pode ver nesta compra (quem não pagou só vê os da casa).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ItemCompra>
     */
    public function itensVisiveisPara(User $user): Collection
    {
        return $this->itens->filter(fn (ItemCompra $i) => $this->pago_por_id === $user->id || $i->ehDaCasa($this->pago_por_id))->values();
    }

    /** Gasto pessoal: todos os itens são de quem pagou. */
    public function ehPessoal(): bool
    {
        return $this->itens->every(fn (ItemCompra $i) => ! $i->ehDaCasa($this->pago_por_id));
    }

    /** Quem pagou edita sempre; o outro só se não houver itens pessoais escondidos dele. */
    public function podeEditar(User $user): bool
    {
        return $this->pago_por_id === $user->id
            || $this->itens->every(fn (ItemCompra $i) => $i->ehDaCasa($this->pago_por_id));
    }
}
