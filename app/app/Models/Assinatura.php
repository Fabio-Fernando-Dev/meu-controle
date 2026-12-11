<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensalidade sem fim (ex.: Google Drive). dono_id nulo = Repartido.
 *
 * @property int $id
 * @property int $produto_id
 * @property int|null $local_id
 * @property int $pago_por_id
 * @property int|null $dono_id
 * @property string $valor
 * @property int $dia_mes
 * @property CarbonInterface $inicio
 * @property CarbonInterface|null $ultimo_lancamento
 * @property bool $ativa
 */
class Assinatura extends Model
{
    protected $table = 'assinaturas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'inicio' => 'date',
            'ultimo_lancamento' => 'date',
            'valor' => 'decimal:2',
            'ativa' => 'boolean',
        ];
    }

    /** @return BelongsTo<Produto, $this> */
    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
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
    public function dono(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dono_id');
    }

    /**
     * Assinatura pessoal (paga e toda de uma pessoa) só aparece para ela; as demais para os dois.
     *
     * @param  Builder<Assinatura>  $query
     */
    public function scopeVisivelPara(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('dono_id')
            ->orWhereColumn('dono_id', '!=', 'pago_por_id')
            ->orWhere('dono_id', $user->id));
    }
}
