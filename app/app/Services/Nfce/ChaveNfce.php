<?php

namespace App\Services\Nfce;

use App\Exceptions\FalhaLeitura;

/**
 * Chave de acesso (44 dígitos) e endereço de consulta tirados do QR code de uma NFC-e.
 *
 * Posições da chave: UF (2), ano/mês (4), CNPJ do emitente (14), modelo (2),
 * série (3), número (9), tipo de emissão (1), código (8), dígito verificador (1).
 */
final class ChaveNfce
{
    public const UF_PARANA = '41';

    public const MODELO_NFCE = '65';

    private function __construct(public readonly string $chave, public readonly string $url) {}

    /** Lê o texto do QR code; recusa (FalhaLeitura) o que não for uma NFC-e válida do Paraná. */
    public static function doQr(string $texto): self
    {
        $texto = trim($texto);
        if (! preg_match('/(?<!\d)(\d{44})(?!\d)/', $texto, $m)) {
            throw new FalhaLeitura('O QR code lido não é de uma NFC-e.');
        }
        $chave = $m[1];

        if (! self::valida($chave)) {
            throw new FalhaLeitura('A chave da NFC-e lida no QR code é inválida (dígito verificador não confere).');
        }
        if (substr($chave, 20, 2) !== self::MODELO_NFCE) {
            throw new FalhaLeitura('O QR code não é de uma NFC-e (cupom fiscal eletrônico).');
        }
        if (substr($chave, 0, 2) !== self::UF_PARANA) {
            throw new FalhaLeitura('Esta nota é de outro estado; por enquanto só a SEFAZ do Paraná é consultada.');
        }

        $partes = parse_url($texto);
        if (! is_array($partes) || ! in_array(strtolower($partes['scheme'] ?? ''), ['http', 'https'], true)
            || ! self::hostPermitido($partes['host'] ?? '')) {
            throw new FalhaLeitura('O QR code aponta para um endereço que não é da SEFAZ-PR.');
        }

        return new self($chave, $texto);
    }

    /** Só endereços da Secretaria da Fazenda do Paraná são consultados. */
    public static function hostPermitido(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        return $host === 'fazenda.pr.gov.br' || str_ends_with($host, '.fazenda.pr.gov.br');
    }

    public static function valida(string $chave): bool
    {
        return (bool) preg_match('/^\d{44}$/', $chave) && self::digito(substr($chave, 0, 43)) === (int) $chave[43];
    }

    /** Dígito verificador (módulo 11, pesos 2 a 9 da direita para a esquerda). */
    public static function digito(string $base43): int
    {
        $soma = 0;
        $peso = 2;
        for ($i = strlen($base43) - 1; $i >= 0; $i--) {
            $soma += (int) $base43[$i] * $peso;
            $peso = $peso === 9 ? 2 : $peso + 1;
        }
        $dv = 11 - ($soma % 11);

        return $dv >= 10 ? 0 : $dv;
    }

    public function cnpj(): string
    {
        return substr($this->chave, 6, 14);
    }
}
