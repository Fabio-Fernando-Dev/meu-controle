<?php

namespace App\Services\Nfce;

use App\Exceptions\FalhaLeitura;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\UriInterface;
use Throwable;

/**
 * Busca os itens de uma NFC-e na página pública de consulta da SEFAZ-PR
 * (o endereço do próprio QR code). Captcha nunca é contornado: vira FalhaLeitura.
 */
class ConsultaSefazPr
{
    /** @return array<string, mixed> formato de envios.dados_extraidos */
    public function consultar(ChaveNfce $chave): array
    {
        try {
            $resposta = Http::timeout(30)
                ->connectTimeout(10)
                ->withUserAgent('Mozilla/5.0 (X11; Linux x86_64) MeuControle/1.0')
                ->withOptions(['allow_redirects' => [
                    'max' => 5,
                    'protocols' => ['http', 'https'],
                    'on_redirect' => function ($req, $res, UriInterface $uri) {
                        if (! ChaveNfce::hostPermitido($uri->getHost())) {
                            throw new FalhaLeitura('A SEFAZ-PR redirecionou para um endereço desconhecido.');
                        }
                    },
                ]])
                ->get($chave->url);
        } catch (FalhaLeitura $e) {
            throw $e;
        } catch (Throwable $e) {
            if ($e->getPrevious() instanceof FalhaLeitura) {
                throw $e->getPrevious();
            }

            throw new FalhaLeitura('Não foi possível acessar o site da SEFAZ-PR agora.');
        }

        if (! $resposta->successful()) {
            throw new FalhaLeitura("A SEFAZ-PR respondeu com erro (HTTP {$resposta->status()}).");
        }

        $charset = null;
        if (preg_match('/charset=([\w-]+)/i', $resposta->header('Content-Type'), $m)) {
            $charset = $m[1];
        }

        return $this->lerPagina($resposta->body(), $chave, $charset);
    }

    /** @return array<string, mixed> */
    public function lerPagina(string $html, ChaveNfce $chave, ?string $charset = null): array
    {
        if (preg_match('/captcha/i', $html)) {
            throw new FalhaLeitura('A SEFAZ-PR pediu captcha; a nota não foi lida automaticamente.');
        }

        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR, $charset);

        $itens = [];
        foreach ($doc->querySelectorAll('#tabResult tr') as $linha) {
            $descricao = $this->texto($linha->querySelector('.txtTit'));
            $total = $this->numero($this->texto($linha->querySelector('.valor')));
            if ($descricao === '' || $total === null) {
                continue;
            }
            $itens[] = [
                'descricao' => $descricao,
                'quantidade' => $this->numero($this->depoisDosDoisPontos($linha->querySelector('.Rqtd'))) ?? 1.0,
                'unidade' => $this->unidade($this->depoisDosDoisPontos($linha->querySelector('.RUN'))),
                'preco_total' => $total,
            ];
        }

        if ($itens === []) {
            throw new FalhaLeitura('A SEFAZ-PR não mostrou os itens desta nota (ela pode ainda não estar disponível; tente mais tarde).');
        }

        $desconto = 0.0;
        foreach ($doc->querySelectorAll('#totalNota div') as $div) {
            if (stripos($this->texto($div->querySelector('label')), 'desconto') !== false) {
                $desconto = $this->numero($this->texto($div->querySelector('.totalNumb'))) ?? 0.0;
            }
        }

        $data = null;
        $corpo = $doc->body->textContent ?? '';
        if (preg_match('/Emiss[ãa]o:?\s*(\d{2})\/(\d{2})\/(\d{4})/u', $corpo, $m)) {
            $data = "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        return [
            'fonte' => 'sefaz',
            'chave_nfce' => $chave->chave,
            'cnpj' => $chave->cnpj(),
            'local' => $this->texto($doc->querySelector('.txtTopo')) ?: null,
            'data' => $data,
            'desconto' => $desconto,
            'itens' => $itens,
        ];
    }

    private function texto(?Element $el): string
    {
        return $el ? Str::squish(str_replace("\u{00A0}", ' ', (string) $el->textContent)) : '';
    }

    /** "Qtde.: 0,535" → "0,535"; "UN: KG" → "KG". */
    private function depoisDosDoisPontos(?Element $el): string
    {
        $texto = $this->texto($el);
        $pos = strrpos($texto, ':');

        return trim($pos === false ? $texto : substr($texto, $pos + 1));
    }

    /** "1.234,56" → 1234.56 */
    private function numero(string $texto): ?float
    {
        if (! preg_match('/-?[\d.]*\d(,\d+)?/', $texto, $m)) {
            return null;
        }

        return (float) str_replace(['.', ','], ['', '.'], $m[0]);
    }

    /** Unidades da nota → unidades do sistema (o resto vira "unid"). */
    private function unidade(string $un): string
    {
        return match (strtoupper(trim($un, ' .'))) {
            'KG', 'KGS', 'QUILO' => 'kg',
            'L', 'LT', 'LTS', 'LITRO' => 'l',
            'M', 'MT', 'METRO' => 'm',
            default => 'unid',
        };
    }
}
