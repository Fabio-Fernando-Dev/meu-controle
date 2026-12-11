<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Filtros comuns a todos os gráficos (ver DESIGN.md, Fase 4).
 */
final readonly class FiltroAnalise
{
    public const MINHA_PARTE = 'minha_parte';

    public const PAGUEI = 'paguei';

    public const DATA_COMPRA = 'compra';

    public const DATA_PARCELA = 'parcela';

    public const TUDO = 'tudo';

    public const CASA = 'casa';

    public const PESSOAL = 'pessoal';

    public CarbonImmutable $inicio;

    public CarbonImmutable $fim;

    public function __construct(
        ?CarbonImmutable $inicio = null,
        ?CarbonImmutable $fim = null,
        public string $visao = self::MINHA_PARTE,
        public string $data = self::DATA_COMPRA,
        public string $escopo = self::TUDO,
    ) {
        // Padrão: os últimos 12 meses, mês atual incluído.
        $this->fim = ($fim ?? CarbonImmutable::now())->endOfDay();
        $this->inicio = ($inicio ?? $this->fim->subMonths(11)->startOfMonth())->startOfDay();
    }

    /**
     * Lê os filtros da URL; valores inválidos voltam ao padrão.
     * O período vem em meses ("2026-03"): do primeiro dia do mês inicial ao último do final.
     */
    public static function deRequest(Request $request): self
    {
        $mes = function (string $campo) use ($request): ?CarbonImmutable {
            $valor = (string) $request->input($campo, '');

            return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $valor) ? CarbonImmutable::createFromFormat('!Y-m', $valor) : null;
        };
        $opcao = fn (string $campo, array $validas) => in_array($request->input($campo), $validas, true) ? $request->input($campo) : $validas[0];

        $inicio = $mes('inicio')?->startOfMonth();
        $fim = $mes('fim')?->endOfMonth();
        if ($inicio && $fim && $inicio->gt($fim)) {
            [$inicio, $fim] = [$fim->startOfMonth(), $inicio->endOfMonth()];
        }

        return new self(
            $inicio,
            $fim,
            $opcao('visao', [self::MINHA_PARTE, self::PAGUEI]),
            $opcao('data', [self::DATA_COMPRA, self::DATA_PARCELA]),
            $opcao('escopo', [self::TUDO, self::CASA, self::PESSOAL]),
        );
    }

    /** @return array{inicio: string, fim: string, visao: string, data: string, escopo: string} Período em meses ("2026-03"). */
    public function paraArray(): array
    {
        return [
            'inicio' => $this->inicio->format('Y-m'),
            'fim' => $this->fim->format('Y-m'),
            'visao' => $this->visao,
            'data' => $this->data,
            'escopo' => $this->escopo,
        ];
    }
}
