<?php

namespace App\Services\Claude;

final class RespostaClaude
{
    public function __construct(
        public readonly string $texto,
        public readonly string $modelo,
        public readonly int $tokensEntrada,
        public readonly int $tokensSaida,
        public readonly ?string $motivoParada,
    ) {}

    /** Custo em US$ pela tabela de preços de config/services.php (modelo desconhecido → preço do configurado). */
    public function custoUsd(): float
    {
        $precos = config('services.anthropic.precos');
        $preco = $precos[$this->modelo] ?? $precos[config('services.anthropic.modelo')] ?? ['entrada' => 0, 'saida' => 0];

        return ($this->tokensEntrada * $preco['entrada'] + $this->tokensSaida * $preco['saida']) / 1_000_000;
    }
}
