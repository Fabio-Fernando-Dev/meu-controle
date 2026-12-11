<?php

namespace App\Services\Claude;

use Anthropic\Beta\Messages\BetaImageBlockParam;
use Anthropic\Beta\Messages\BetaOutputConfig\Effort;
use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Beta\Messages\BetaTextBlockParam;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Exceptions\FalhaLeitura;
use Throwable;

/**
 * Chamada única à API do Claude com resposta em JSON validado por esquema.
 * Isolada aqui para que os testes troquem esta classe por uma simulada.
 */
class ClienteClaude
{
    /**
     * @param  list<BetaImageBlockParam|BetaTextBlockParam>  $conteudo  blocos da mensagem do usuário (imagem, texto)
     * @param  array<string, mixed>  $esquema  JSON Schema da resposta
     */
    public function json(string $sistema, array $conteudo, array $esquema, int $maxTokens = 16000): RespostaClaude
    {
        $chave = config('services.anthropic.key');
        if (! is_string($chave) || $chave === '') {
            throw new FalhaLeitura('A chave da API do Claude (ANTHROPIC_API_KEY) não está configurada no .env.');
        }

        try {
            $mensagem = (new Client(apiKey: $chave))->beta->messages->create(
                maxTokens: $maxTokens,
                model: (string) config('services.anthropic.modelo'),
                system: $sistema,
                messages: [['role' => 'user', 'content' => $conteudo]],
                outputConfig: [
                    'effort' => Effort::tryFrom((string) config('services.anthropic.esforco')) ?? Effort::MEDIUM,
                    'format' => ['type' => 'json_schema', 'schema' => $esquema],
                ],
                // Se o modelo recusar, a própria API tenta outro modelo adequado.
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
                requestOptions: ['timeout' => 100.0, 'maxRetries' => 1],
            );
        } catch (APIStatusException $e) {
            throw new FalhaLeitura("O Claude não respondeu agora ({$e->getType()}). Tente enviar de novo mais tarde.");
        } catch (Throwable $e) {
            throw new FalhaLeitura('Não foi possível falar com o Claude agora (sem conexão ou tempo esgotado).');
        }

        $texto = '';
        foreach ($mensagem->content as $bloco) {
            if ($bloco instanceof BetaTextBlock) {
                $texto .= $bloco->text;
            }
        }

        return new RespostaClaude(
            texto: $texto,
            modelo: $mensagem->model,
            tokensEntrada: $mensagem->usage->inputTokens,
            tokensSaida: $mensagem->usage->outputTokens,
            motivoParada: $mensagem->stopReason,
        );
    }
}
