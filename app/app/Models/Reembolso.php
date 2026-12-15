<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Reembolso extends Model
{
    protected $table = 'reembolsos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'valor' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function recebidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recebido_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function dono(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dono_id');
    }
}
