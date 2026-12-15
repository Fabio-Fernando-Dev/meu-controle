<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Produto extends Model
{
    protected $table = 'produtos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'entra_na_lista' => 'boolean',
            'acompanhado' => 'boolean',
        ];
    }

    /** @return BelongsTo<Categoria, $this> */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    /** @return HasMany<ProdutoAlias, $this> */
    public function aliases(): HasMany
    {
        return $this->hasMany(ProdutoAlias::class);
    }

    /** @return HasMany<ItemCompra, $this> */
    public function itens(): HasMany
    {
        return $this->hasMany(ItemCompra::class);
    }
}
