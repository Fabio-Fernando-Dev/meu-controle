<?php

namespace App\Services\Claude;

use Anthropic\Beta\Messages\BetaBase64ImageSource;
use Anthropic\Beta\Messages\BetaBase64ImageSource\MediaType;
use Anthropic\Beta\Messages\BetaImageBlockParam;
use Anthropic\Beta\Messages\BetaTextBlockParam;
use App\Exceptions\FalhaLeitura;

/** Lê a foto de um cupom fiscal com o Claude (visão) e devolve no formato de envios.dados_extraidos. */
class LeitorFotoNota
{
    /** Lado maior da imagem enviada (o Claude reduz o que passar disso). */
    private const LADO_MAXIMO = 2576;

    private const SISTEMA = <<<'TXT'
        Você lê fotos de cupons fiscais brasileiros (NFC-e e similares) para um sistema de controle de gastos domésticos.
        Transcreva o que está impresso; não invente. Campo ilegível ou ausente → null.
        - local: nome do estabelecimento (nome fantasia, se houver; senão a razão social).
        - cnpj e chave_nfce: só os dígitos. A chave de acesso tem 44 dígitos e costuma vir em grupos de 4 perto do QR code.
        - data: data da compra (emissão), no formato AAAA-MM-DD.
        - itens: um por linha da nota, na ordem impressa, com a descrição como está impressa. quantidade é a quantidade comprada (ex.: 0,538 kg → 0.538). unidade: kg para itens pesados, l para litros, m para metros, senão unid. preco_total é o valor total do item (coluna de total), não o unitário, e sem descontar descontos.
        - desconto: soma de todos os descontos da nota, inclusive os descontos por item (número positivo; 0 se não houver).
        - total: valor total pago impresso na nota.
        - observacao: avise em uma frase curta se algo precisa ser conferido (trecho ilegível, item cortado na foto); senão null.
        - legivel: false se a imagem não for uma nota fiscal ou estiver ilegível demais para tirar os itens.
        - categoria de cada item: a categoria da lista do esquema que melhor descreve o produto; null se nenhuma servir.
        TXT;

    public function __construct(private ClienteClaude $claude) {}

    /** @return array<string, mixed> */
    public function ler(string $caminho, ?int $userId = null): array
    {
        $resposta = $this->claude->json(self::SISTEMA, [
            BetaImageBlockParam::with(source: BetaBase64ImageSource::with(data: $this->imagem($caminho), mediaType: MediaType::IMAGE_JPEG)),
            BetaTextBlockParam::with(text: 'Leia esta nota fiscal.'),
        ], DadosLidos::esquema(DadosLidos::categorias()));

        return DadosLidos::validar(DadosLidos::decodificar($resposta, 'foto', $userId), 'nesta foto');
    }

    /** JPEG em base64, na orientação certa e com no máximo LADO_MAXIMO pixels no lado maior. */
    private function imagem(string $caminho): string
    {
        $conteudo = @file_get_contents($caminho);
        $img = $conteudo === false ? false : @imagecreatefromstring($conteudo);
        if ($img === false) {
            throw new FalhaLeitura('Não consegui abrir a imagem enviada.');
        }

        $exif = function_exists('exif_read_data') ? @exif_read_data($caminho) : false;
        $giro = match (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1) {
            3 => 180, 6 => -90, 8 => 90, default => 0,
        };
        if ($giro !== 0) {
            $img = imagerotate($img, $giro, 0) ?: $img;
        }

        $w = imagesx($img);
        $h = imagesy($img);
        if (max($w, $h) > self::LADO_MAXIMO) {
            $fator = self::LADO_MAXIMO / max($w, $h);
            $img = imagescale($img, max(1, (int) round($w * $fator)), max(1, (int) round($h * $fator))) ?: $img;
        }

        ob_start();
        imagejpeg($img, null, 88);

        return base64_encode((string) ob_get_clean());
    }
}
