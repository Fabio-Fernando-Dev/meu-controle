<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Transferencia extends Model
{
    protected $table = 'transferencias';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'valor' => 'decimal:2',
        ];
    }

    public function de(): BelongsTo
    {
        return $this->belongsTo(User::class, 'de_id');
    }

    public function para(): BelongsTo
    {
        return $this->belongsTo(User::class, 'para_id');
    }
}
