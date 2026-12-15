<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pendencia extends Model
{
    protected $table = 'pendencias';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'dados' => 'array',
            'resolvida_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function resolvidaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolvida_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function dono(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dono_id');
    }

    /**
     * Pendências compartilhadas e as do próprio usuário.
     *
     * @param  Builder<Pendencia>  $query
     */
    public function scopeVisivelPara(Builder $query, User $user): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('dono_id')->orWhere('dono_id', $user->id));
    }

    /** @param  Builder<Pendencia>  $query */
    public function scopeAbertas(Builder $query): void
    {
        $query->whereNull('resolvida_em');
    }

    public function resolver(User $user, string $resolucao): void
    {
        $this->update(['resolvida_em' => now(), 'resolvida_por_id' => $user->id, 'resolucao' => $resolucao]);
    }

    /** "item" ou "reembolso", para quase_duplicado. */
    public function variante(): ?string
    {
        if ($this->tipo !== 'quase_duplicado') {
            return null;
        }

        return isset($this->dados['casa']) ? 'item' : 'reembolso';
    }
}
