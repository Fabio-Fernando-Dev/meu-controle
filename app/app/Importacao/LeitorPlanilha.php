<?php

namespace App\Importacao;

use PhpOffice\PhpSpreadsheet\IOFactory;

class LeitorPlanilha
{
    /**
     * Lê as abas pedidas de um .xlsx sem alterá-lo.
     *
     * Células com fórmula trazem o último valor calculado pelo Google Sheets/Excel.
     *
     * @param  list<string>  $abas
     * @return array<string, array<int, array<string, mixed>>> aba => [nº da linha => [coluna => valor]]
     */
    public static function ler(string $arquivo, array $abas): array
    {
        $leitor = IOFactory::createReader('Xlsx');
        $leitor->setReadDataOnly(true);
        $leitor->setLoadSheetsOnly($abas);

        $planilha = $leitor->load($arquivo);
        $resultado = [];

        foreach ($planilha->getWorksheetIterator() as $aba) {
            $linhas = [];
            foreach ($aba->getRowIterator() as $linha) {
                $celulas = $linha->getCellIterator();
                $celulas->setIterateOnlyExistingCells(true);
                foreach ($celulas as $celula) {
                    // Fórmula: usa o último valor calculado pela planilha, não o texto da fórmula.
                    $linhas[$linha->getRowIndex()][$celula->getColumn()] = $celula->isFormula()
                        ? $celula->getOldCalculatedValue()
                        : $celula->getValue();
                }
            }
            $resultado[$aba->getTitle()] = $linhas;
        }

        $planilha->disconnectWorksheets();

        return $resultado;
    }
}
