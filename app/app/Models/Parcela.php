<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Parcela extends Model
{
    protected $table = 'parcelas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'vencimento' => 'date',
            'valor' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Compra, $this> */
    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }
}
