<?php

namespace App\Services\Audio;

use App\Exceptions\FalhaLeitura;
use Illuminate\Support\Facades\Process;
use Throwable;

/** Transcreve áudio localmente com o Whisper (script whisper/transcrever.py no ambiente whisper/.venv). */
class TranscritorAudio
{
    public function transcrever(string $caminho): string
    {
        $maximo = (int) config('services.whisper.max_segundos');

        try {
            $r = Process::timeout(150)
                ->env(['HF_HUB_DISABLE_TELEMETRY' => '1'])
                ->run([
                    (string) config('services.whisper.python'), '-I', (string) config('services.whisper.script'), $caminho,
                    '--modelo', (string) config('services.whisper.modelo'),
                    '--modelos', (string) config('services.whisper.modelos'),
                    '--max-segundos', (string) $maximo,
                ]);
        } catch (Throwable $e) {
            throw new FalhaLeitura(str_contains($e::class, 'Timed')
                ? 'A transcrição do áudio demorou demais.'
                : 'Não foi possível rodar a transcrição do áudio (Whisper).');
        }

        $saida = json_decode(trim($r->output()), true);
        if (! is_array($saida)) {
            throw new FalhaLeitura($r->exitCode() === 127
                ? 'O Whisper não está instalado (pasta whisper/.venv).'
                : 'A transcrição do áudio falhou.');
        }
        if (($saida['erro'] ?? null) === 'longo') {
            throw new FalhaLeitura('O áudio tem mais de '.intdiv($maximo, 60).' minutos; grave mensagens mais curtas.');
        }
        if (isset($saida['erro'])) {
            throw new FalhaLeitura('A transcrição do áudio falhou: '.$saida['erro']);
        }

        $texto = trim((string) ($saida['texto'] ?? ''));
        if ($texto === '') {
            throw new FalhaLeitura('Não entendi nada no áudio.');
        }

        return $texto;
    }
}
