<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Local extends Model
{
    protected $table = 'locais';

    protected $guarded = ['id'];

    public function compras(): HasMany
    {
        return $this->hasMany(Compra::class);
    }
}
