<?php

namespace App\Services\Claude;

use Anthropic\Beta\Messages\BetaTextBlockParam;

/** Transforma a transcrição de um áudio ("comprei no Condor ontem...") numa compra, com o Claude. */
class LeitorTextoCompra
{
    private const SISTEMA = <<<'TXT'
        Você recebe a transcrição automática (pode ter erros) de um áudio em que uma pessoa descreve uma compra, para um sistema de controle de gastos domésticos. Hoje é %s.
        Monte a compra só com o que foi dito; não invente.
        - local: onde comprou, como a pessoa disse; null se não disse.
        - data: no formato AAAA-MM-DD; resolva "hoje", "ontem", "sexta" etc. em relação a hoje; null se não disse.
        - itens: um por produto mencionado, com uma descrição curta do produto (corrija erros óbvios de transcrição). quantidade e unidade (kg, l, m ou unid). preco_total é o valor total pago pelo item: se a pessoa disse o preço unitário e a quantidade, multiplique; se não disse o preço, null.
        - Se a pessoa disse só o valor total, sem itens, crie um item com uma descrição geral e esse valor.
        - desconto: se foi mencionado; senão 0. total: o total mencionado, se houver; senão null.
        - cnpj e chave_nfce: sempre null.
        - observacao: em uma frase curta, o que a pessoa deve conferir (trecho confuso, valor duvidoso); senão null.
        - legivel: false se o texto não descreve uma compra.
        - categoria de cada item: a categoria da lista do esquema que melhor descreve o produto; null se nenhuma servir.
        TXT;

    private const DIAS = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

    public function __construct(private ClienteClaude $claude) {}

    /** @return array<string, mixed> formato de envios.dados_extraidos, com a transcrição */
    public function ler(string $transcricao, ?int $userId = null): array
    {
        $hoje = now();
        $resposta = $this->claude->json(
            sprintf(self::SISTEMA, $hoje->format('Y-m-d').' ('.self::DIAS[$hoje->dayOfWeek].')'),
            [BetaTextBlockParam::with(text: "Transcrição do áudio:\n\n".$transcricao)],
            DadosLidos::esquema(DadosLidos::categorias()),
            8000,
        );

        $dados = DadosLidos::validar(DadosLidos::decodificar($resposta, 'audio', $userId), 'neste áudio', precoOpcional: true);
        $dados['transcricao'] = $transcricao;

        return $dados;
    }
}
