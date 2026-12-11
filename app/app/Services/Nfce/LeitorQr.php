<?php

namespace App\Services\Nfce;

use Illuminate\Support\Facades\Process;

/** Lê QR codes de uma imagem com o zbarimg (pacote zbar-tools). */
class LeitorQr
{
    /** Texto do primeiro QR code encontrado (de preferência o da SEFAZ), ou null. */
    public function ler(string $caminho): ?string
    {
        $resultado = Process::timeout(60)->run(['zbarimg', '--raw', '-q', '-Sdisable', '-Sqrcode.enable', $caminho]);
        if (! $resultado->successful()) {
            return null; // código 4 = nenhum código encontrado
        }

        $textos = array_values(array_filter(array_map('trim', explode("\n", $resultado->output()))));
        foreach ($textos as $texto) {
            if (stripos($texto, 'fazenda.pr.gov.br') !== false) {
                return $texto;
            }
        }

        return $textos[0] ?? null;
    }
}
