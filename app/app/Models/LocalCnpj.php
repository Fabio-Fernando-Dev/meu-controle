<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $cnpj
 * @property int $local_id
 */
class LocalCnpj extends Model
{
    protected $table = 'local_cnpjs';

    protected $guarded = ['id'];

    /** @return BelongsTo<Local, $this> */
    public function local(): BelongsTo
    {
        return $this->belongsTo(Local::class);
    }
}
