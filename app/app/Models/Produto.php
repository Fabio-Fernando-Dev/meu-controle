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

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(ProdutoAlias::class);
    }

    public function itens(): HasMany
    {
        return $this->hasMany(ItemCompra::class);
    }
}
