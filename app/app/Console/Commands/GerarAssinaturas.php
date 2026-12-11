<?php

namespace App\Console\Commands;

use App\Services\GeradorAssinaturas;
use Illuminate\Console\Command;

class GerarAssinaturas extends Command
{
    protected $signature = 'assinaturas:gerar';

    protected $description = 'Cria os lançamentos mensais das assinaturas para revisar (não duplica o mês)';

    public function handle(GeradorAssinaturas $gerador): int
    {
        $n = $gerador->gerar();
        $this->info($n === 0 ? 'Nenhum lançamento novo.' : "{$n} lançamento(s) criado(s) para revisar.");

        return self::SUCCESS;
    }
}
