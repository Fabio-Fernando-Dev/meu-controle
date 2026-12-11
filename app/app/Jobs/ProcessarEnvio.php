<?php

namespace App\Jobs;

use App\Exceptions\FalhaLeitura;
use App\Exceptions\NotaRepetida;
use App\Models\Envio;
use App\Services\Audio\TranscritorAudio;
use App\Services\Claude\LeitorFotoNota;
use App\Services\Claude\LeitorTextoCompra;
use App\Services\Nfce\ChaveNfce;
use App\Services\Nfce\ConsultaSefazPr;
use App\Services\Nfce\LeitorQr;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Lê a foto ou o áudio de um envio em segundo plano e deixa o resultado
 * "aguardando revisão" (ou "falhou", com o motivo). O arquivo é sempre apagado.
 *
 * Foto: QR code da NFC-e → consulta na SEFAZ-PR; se não der, a foto vai para o
 * Claude (visão). Áudio: transcrição local com o Whisper → Claude estrutura o texto.
 */
class ProcessarEnvio implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Segundos; a fila (retry_after em config/queue.php) espera mais que isso antes de desistir. */
    public int $timeout = 280;

    public function __construct(public Envio $envio) {}

    public function handle(LeitorQr $qr, ConsultaSefazPr $sefaz, LeitorFotoNota $claude, TranscritorAudio $whisper, LeitorTextoCompra $texto): void
    {
        $envio = $this->envio->fresh();
        if (! $envio || $envio->status !== Envio::PROCESSANDO) {
            return;
        }

        try {
            $dados = $envio->dados_extraidos ?? $this->ler($envio, $qr, $sefaz, $claude, $whisper, $texto);
            $chave = $dados['chave_nfce'] ?? $envio->chave_nfce;

            if ($chave && Envio::chaveJaUsada($chave, $envio->id)) {
                throw new NotaRepetida;
            }

            if (empty($dados['itens'])) {
                $this->falhar($envio, 'Nenhum item foi encontrado.');

                return;
            }

            $envio->update([
                'status' => Envio::AGUARDANDO_REVISAO,
                'dados_extraidos' => $dados,
                'chave_nfce' => $chave,
                'erro' => null,
            ]);
        } catch (FalhaLeitura $e) {
            $this->falhar($envio, $e->getMessage());
        } finally {
            $this->apagarArquivo($envio);
        }
    }

    public function failed(?Throwable $e): void
    {
        $envio = $this->envio->fresh();
        if ($envio) {
            $this->falhar($envio, 'Erro inesperado ao processar: '.($e?->getMessage() ?? 'desconhecido'));
            $this->apagarArquivo($envio);
        }
    }

    /** @return array<string, mixed> */
    private function ler(Envio $envio, LeitorQr $qr, ConsultaSefazPr $sefaz, LeitorFotoNota $claude, TranscritorAudio $whisper, LeitorTextoCompra $texto): array
    {
        if (! $envio->arquivo || ! Storage::disk('local')->exists($envio->arquivo)) {
            throw new FalhaLeitura('O arquivo enviado não foi encontrado.');
        }
        $caminho = Storage::disk('local')->path($envio->arquivo);

        if ($envio->tipo === 'audio') {
            return $texto->ler($whisper->transcrever($caminho), $envio->enviado_por_id);
        }
        if ($envio->tipo !== 'foto') {
            throw new FalhaLeitura('Tipo de envio sem leitura automática.');
        }

        // 1º QR code + SEFAZ (dados oficiais e sem custo).
        try {
            $conteudoQr = $qr->ler($caminho);
            if (! $conteudoQr) {
                throw new FalhaLeitura('Não encontrei o QR code da NFC-e na foto.');
            }
            $chave = ChaveNfce::doQr($conteudoQr);
            $envio->update(['chave_nfce' => $chave->chave]);
            if (Envio::chaveJaUsada($chave->chave, $envio->id)) {
                throw new NotaRepetida;
            }

            return $sefaz->consultar($chave);
        } catch (NotaRepetida $e) {
            throw $e;
        } catch (FalhaLeitura $e) {
            $motivo = $e->getMessage();
        }

        // 2º a foto vai para o Claude.
        try {
            $dados = $claude->ler($caminho, $envio->enviado_por_id);
        } catch (FalhaLeitura $e) {
            throw new FalhaLeitura(rtrim($motivo, '.').'. Leitura pela foto: '.$e->getMessage());
        }
        $dados['chave_nfce'] = $envio->chave_nfce ?? $dados['chave_nfce']; // a do QR vale mais
        $dados['avisos'] = [rtrim($motivo, '.').'; a nota foi lida pela foto.', ...$dados['avisos']];

        return $dados;
    }

    private function falhar(Envio $envio, string $motivo): void
    {
        $envio->update(['status' => Envio::FALHOU, 'erro' => $motivo]);
    }

    private function apagarArquivo(Envio $envio): void
    {
        if ($envio->arquivo) {
            Storage::disk('local')->delete($envio->arquivo);
            $envio->update(['arquivo' => null]);
        }
    }
}
