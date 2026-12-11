<?php

namespace App\Services;

use App\Models\HistoricoAlteracao;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** Auditoria: quem fez o quê e quando (ver DESIGN.md, 2. Usuários e permissões). */
class HistoricoService
{
    public static function registrar(Model $modelo, string $acao, ?array $antes, ?array $depois): void
    {
        if ($antes === $depois) {
            return;
        }

        HistoricoAlteracao::create([
            'user_id' => Auth::id(),
            'auditavel_type' => $modelo->getMorphClass(),
            'auditavel_id' => $modelo->getKey(),
            'acao' => $acao,
            'antes' => $antes,
            'depois' => $depois,
        ]);
    }
}
