<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Foto ou áudio enviado para virar compra. Só quem enviou vê e revisa.
 *
 * dados_extraidos: {
 *   data?: "aaaa-mm-dd", local?: string, desconto?: float, chave_nfce?: string,
 *   itens: [{ descricao: string, quantidade?: float, unidade?: string, preco_total: float }]
 * }
 *
 * @property int $id
 * @property string $tipo
 * @property string $status
 * @property int $enviado_por_id
 * @property int|null $pago_por_id
 * @property int|null $dono_padrao_id
 * @property string|null $arquivo
 * @property array<string, mixed>|null $dados_extraidos
 * @property string|null $erro
 * @property string|null $chave_nfce
 * @property int|null $compra_id
 * @property Carbon|null $created_at
 */
class Envio extends Model
{
    public const PROCESSANDO = 'processando';

    public const AGUARDANDO_REVISAO = 'aguardando_revisao';

    public const FALHOU = 'falhou';

    public const CONCLUIDO = 'concluido';

    protected $table = 'envios';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'dados_extraidos' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function enviadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enviado_por_id');
    }

    /** @return BelongsTo<Compra, $this> */
    public function compra(): BelongsTo
    {
        return $this->belongsTo(Compra::class);
    }

    /** @param Builder<self> $query */
    public function scopeDe(Builder $query, User $user): void
    {
        $query->where('enviado_por_id', $user->id);
    }

    /**
     * Envios que ainda pedem atenção (processando, aguardando revisão ou com falha).
     *
     * @param  Builder<self>  $query
     */
    public function scopeAbertos(Builder $query): void
    {
        $query->where('status', '!=', self::CONCLUIDO);
    }

    public function podeRevisar(User $user): bool
    {
        return $this->enviado_por_id === $user->id && $this->status === self::AGUARDANDO_REVISAO;
    }

    /** A chave da NFC-e já foi usada numa compra ou noutro envio em aberto? */
    public static function chaveJaUsada(string $chave, ?int $ignorarId = null): bool
    {
        return Compra::where('chave_nfce', $chave)->exists()
            || self::where('chave_nfce', $chave)
                ->whereIn('status', [self::PROCESSANDO, self::AGUARDANDO_REVISAO])
                ->when($ignorarId, fn (Builder $q) => $q->whereKeyNot($ignorarId))
                ->exists();
    }
}
