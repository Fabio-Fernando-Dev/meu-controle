<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Gera .xlsx pequenos com o mesmo formato das planilhas reais (casa e pessoal). */
trait PlanilhasDeTeste
{
    /** @var list<string> */
    private array $arquivosTemporarios = [];

    /** Data no formato serial do Excel/Google Sheets. */
    protected function serial(string $data): int
    {
        return (int) CarbonImmutable::create(1899, 12, 30)->diffInDays(CarbonImmutable::parse($data));
    }

    /**
     * Linha da aba Entradas da casa: A data, B produto, C local, D tipo, E quant., F nº emb., G preço,
     * J quem pagou, K divisão, O unidade, P valor Joice, Q valor Fabio.
     */
    protected function entradaCasa(string $data, string $produto, string $local, string $tipo, float $quant, float $num, float $preco, string $pagou, string $divisao, string $unid = 'unid', float $valorJoice = 0, float $valorFabio = 0): array
    {
        return ['A' => $this->serial($data), 'B' => $produto, 'C' => $local, 'D' => $tipo, 'E' => $quant, 'F' => $num, 'G' => $preco,
            'I' => round($preco * $num, 2), 'J' => $pagou, 'K' => $divisao, 'O' => $unid, 'P' => $valorJoice, 'Q' => $valorFabio];
    }

    /** Linha da aba Entradas pessoal (tudo pago pelo Fabio): mesmas colunas A–I, unidade em M. */
    protected function entradaPessoal(string $data, string $produto, string $local, string $tipo, float $quant, float $num, float $preco, string $unid = 'unid'): array
    {
        return ['A' => $this->serial($data), 'B' => $produto, 'C' => $local, 'D' => $tipo, 'E' => $quant, 'F' => $num, 'G' => $preco,
            'I' => round($preco * $num, 2), 'M' => $unid];
    }

    /** Aba Itens: B nome, C categoria, D unidade. */
    protected function item(string $nome, string $categoria, string $unidade = 'unid'): array
    {
        return ['B' => $nome, 'C' => $categoria, 'D' => $unidade];
    }

    /** Aba Parcelado: A data, B produto, C local, D quant., E unid., F nº emb., G nº parcelas, I valor da parcela. */
    protected function parcelado(?string $data, string $produto, string $local, int $parcelas, float $valorParcela): array
    {
        return ['A' => $data ? $this->serial($data) : '', 'B' => $produto, 'C' => $local, 'D' => 1, 'E' => 'unid', 'F' => 1, 'G' => $parcelas, 'I' => $valorParcela];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $casa  aba => linhas (sem cabeçalho)
     * @param  array<string, list<array<string, mixed>>>  $pessoal
     * @return array{0: string, 1: string} caminhos dos arquivos casa e pessoal
     */
    protected function planilhas(array $casa, array $pessoal): array
    {
        return [
            $this->gravar($casa + ['Entradas' => [], 'Itens' => [], 'Lista de Compras' => [], 'Balanço' => []]),
            $this->gravar($pessoal + ['Entradas' => [], 'Itens' => [], 'Parcelado' => [], 'Lista de Compras' => []]),
        ];
    }

    private function gravar(array $abas): string
    {
        $planilha = new Spreadsheet;
        $planilha->removeSheetByIndex(0);

        foreach ($abas as $nome => $linhas) {
            $aba = $planilha->createSheet();
            $aba->setTitle($nome);
            $aba->setCellValue('A1', 'cabeçalho');
            foreach (array_values($linhas) as $i => $linha) {
                foreach ($linha as $coluna => $valor) {
                    $aba->setCellValue($coluna.($i + 2), $valor);
                }
            }
        }

        $arquivo = tempnam(sys_get_temp_dir(), 'planilha').'.xlsx';
        (new Xlsx($planilha))->save($arquivo);
        $this->arquivosTemporarios[] = $arquivo;

        return $arquivo;
    }

    protected function tearDown(): void
    {
        foreach ($this->arquivosTemporarios as $arquivo) {
            @unlink($arquivo);
        }
        parent::tearDown();
    }
}
