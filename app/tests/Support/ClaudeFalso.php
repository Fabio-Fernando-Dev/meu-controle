<?php

namespace Tests\Support;

use Anthropic\Beta\Messages\BetaImageBlockParam;
use Anthropic\Beta\Messages\BetaTextBlockParam;
use App\Exceptions\FalhaLeitura;
use App\Services\Claude\ClienteClaude;
use App\Services\Claude\RespostaClaude;

/** Substitui a API do Claude nos testes: nada sai para a internet. */
class ClaudeFalso extends ClienteClaude
{
    /** @var list<array{sistema: string, conteudo: list<BetaImageBlockParam|BetaTextBlockParam>}> */
    public array $chamadas = [];

    /** @param array<string, mixed>|null $resposta null = Claude indisponível */
    public function __construct(
        public ?array $resposta = null,
        public ?string $motivoParada = 'end_turn',
        public string $modelo = 'claude-opus-5-5',
    ) {}

    public function json(string $sistema, array $conteudo, array $esquema, int $maxTokens = 16000): RespostaClaude
    {
        $this->chamadas[] = ['sistema' => $sistema, 'conteudo' => $conteudo];
        if ($this->resposta === null) {
            throw new FalhaLeitura('Claude indisponível (teste).');
        }

        return new RespostaClaude(json_encode($this->resposta), $this->modelo, 2000, 1000, $this->motivoParada);
    }
}
