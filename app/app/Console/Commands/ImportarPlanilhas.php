<?php

namespace App\Console\Commands;

use App\Importacao\ImportadorPlanilhas;
use App\Models\Compra;
use App\Models\ItemCompra;
use App\Models\Parcela;
use App\Models\Pendencia;
use App\Models\Produto;
use App\Models\User;
use App\Services\SaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ImportarPlanilhas extends Command
{
    protected $signature = 'importar:planilhas
        {--casa= : Caminho da planilha da casa}
        {--pessoal= : Caminho da planilha pessoal}
        {--simular : Faz tudo e desfaz no final, sem gravar nada}
        {--limpar : Apaga os dados importados antes (compras, produtos, etc.; usuários ficam)}';

    protected $description = 'Importa as planilhas "Controle Financeiro da Casa" e "Controle Financeiro"';

    /** Tabelas do domínio, na ordem segura para apagar. */
    private const TABELAS = [
        'uso_api', 'historico_alteracoes', 'pendencias', 'lista_compras', 'reembolsos', 'transferencias',
        'assinaturas', 'parcelas', 'itens_compra', 'compras', 'produto_aliases', 'produtos', 'locais', 'categorias',
    ];

    public function handle(SaldoService $saldo): int
    {
        $downloads = rtrim((string) getenv('HOME'), '/').'/Downloads';
        $casa = $this->option('casa') ?: "{$downloads}/Controle Financeiro da Casa.xlsx";
        $pessoal = $this->option('pessoal') ?: "{$downloads}/Controle Financeiro.xlsx";
        $simular = (bool) $this->option('simular');

        foreach ([$casa, $pessoal] as $arquivo) {
            if (! is_file($arquivo)) {
                $this->error("Arquivo não encontrado: {$arquivo}");

                return self::FAILURE;
            }
        }

        if (! $this->option('limpar') && (Compra::exists() || Produto::exists())) {
            $this->error('O banco já tem dados importados. Use --limpar para apagá-los e importar de novo.');

            return self::FAILURE;
        }

        if ($this->option('limpar') && ! $simular
            && ! $this->confirm('Isso apaga compras, produtos, transferências, pendências etc. já gravados. Continuar?')) {
            return self::FAILURE;
        }

        $this->info($simular ? 'SIMULAÇÃO: nada será gravado.' : 'Importando...');
        $inicio = microtime(true);

        DB::beginTransaction();
        try {
            if ($this->option('limpar')) {
                foreach (self::TABELAS as $tabela) {
                    DB::table($tabela)->delete(); // DELETE (não TRUNCATE) para respeitar a transação
                }
            }

            $importador = new ImportadorPlanilhas($casa, $pessoal);
            $contagem = $importador->executar();
            $this->relatorio($contagem, $importador->balanco, $importador->lacunas, $saldo);

            $simular ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->newLine();
        $this->info(sprintf('%s em %.1fs.', $simular ? 'Simulação concluída (desfeita)' : 'Importação gravada', microtime(true) - $inicio));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $contagem
     * @param  array<string, float>  $balanco
     * @param  list<array<string, mixed>>  $lacunas
     */
    private function relatorio(array $contagem, array $balanco, array $lacunas, SaldoService $saldo): void
    {
        ksort($contagem);
        $this->newLine();
        $this->table(['O que', 'Quantidade'], collect($contagem)->map(fn ($v, $k) => [str_replace('_', ' ', $k), $v])->values()->all());

        $fabio = User::where('name', 'Fabio')->first();
        $joice = User::where('name', 'Joice')->first();
        $s = $saldo->calcular($fabio, $joice);

        // A planilha contava compras parceladas da casa inteiras na data da compra;
        // o sistema conta parcela a parcela. A diferença são as parcelas ainda por vencer.
        $futuras = Parcela::query()
            ->where('vencimento', '>', now()->endOfDay())
            ->whereHas('compra', fn ($q) => $q->where('origem', 'importacao'))
            ->with('compra.itens')
            ->get()
            ->sum(function (Parcela $p) use ($fabio, $joice) {
                $compra = $p->compra;
                $outro = $compra->pago_por_id === $fabio->id ? $joice->id : $fabio->id;
                $sinal = $compra->pago_por_id === $fabio->id ? 1 : -1;
                $parteOutro = $compra->itens->sum(fn ($i) => $i->dono_id === null ? $i->valorEfetivo() / 2 : ($i->dono_id === $outro ? $i->valorEfetivo() : 0));
                $total = (float) $compra->valor_total_parcelado ?: 1;

                return $sinal * $parteOutro * (float) $p->valor / $total;
            });

        $this->newLine();
        $this->info('Conferência do saldo (hoje)');
        $this->table(['', 'Planilha (aba Balanço)', 'Sistema', 'Diferença'], [
            ['Joice deve ao Fabio', $this->brl($balanco['joice_deve']), $this->brl($s['b_deve_a']), $this->brl($s['b_deve_a'] - $balanco['joice_deve'])],
            ['Fabio deve à Joice', $this->brl($balanco['fabio_deve']), $this->brl($s['a_deve_b']), $this->brl($s['a_deve_b'] - $balanco['fabio_deve'])],
            ['Saldo (Joice → Fabio)', $this->brl($balanco['saldo']), $this->brl($s['saldo']), $this->brl($s['saldo'] - $balanco['saldo'])],
        ]);
        $this->line('Parcelas a vencer que ainda não contam no saldo (efeito líquido para o Fabio): '.$this->brl($futuras));

        // Parcelas que a planilha da casa esqueceu de lançar e o sistema passa a cobrar (Q62).
        $efeitoLacunas = 0.0;
        $linhasLacunas = [];
        foreach ($lacunas as $l) {
            $parte = match ($l['divisao']) {
                'Repartido' => $l['valor'] / 2,
                'Joice' => $l['pagou'] === 'Fabio' ? $l['valor'] : 0.0,
                'Fabio' => $l['pagou'] === 'Joice' ? $l['valor'] : 0.0,
                default => 0.0,
            };
            $efeito = $l['pagou'] === 'Fabio' ? $parte : -$parte;
            $efeitoLacunas += $efeito;
            $linhasLacunas[] = [$l['produto'], $l['vencimento']->format('d/m/Y'), $this->brl($l['valor']), $l['pagou'], $l['divisao'], $this->brl($efeito)];
        }
        $this->line('Parcelas esquecidas na planilha da casa, agora cobradas (efeito líquido para o Fabio): '.$this->brl($efeitoLacunas));
        if ($linhasLacunas) {
            $this->table(['Produto', 'Parcela de', 'Valor', 'Pagou', 'Divisão', 'Efeito no saldo'], $linhasLacunas);
        }

        // Juros: a planilha usava o preço à vista no saldo; o sistema usa o valor com juros.
        $itensComJuros = ItemCompra::query()
            ->where('juros', '!=', 0)
            ->with(['compra', 'produto'])
            ->get();
        $efeitoJuros = $itensComJuros->sum(function ($i) use ($fabio, $joice) {
            $outro = $i->compra->pago_por_id === $fabio->id ? $joice->id : $fabio->id;
            $sinal = $i->compra->pago_por_id === $fabio->id ? 1 : -1;
            $parte = $i->dono_id === null ? 0.5 : ($i->dono_id === $outro ? 1 : 0);

            return $sinal * $parte * (float) $i->juros;
        });
        $this->line('Juros de compras parceladas que entram no saldo (efeito líquido para o Fabio): '.$this->brl($efeitoJuros));
        $this->table(['Data', 'Produto', 'Pagou', 'Divisão', 'À vista', 'Juros'],
            $itensComJuros->filter(fn ($i) => $i->dono_id !== $i->compra->pago_por_id)
                ->sortByDesc(fn ($i) => abs((float) $i->juros))->take(12)
                ->map(fn ($i) => [
                    $i->compra->data->format('d/m/Y'), $i->produto->nome,
                    $i->compra->pago_por_id === $fabio->id ? 'Fabio' : 'Joice',
                    $i->dono_id === null ? 'Repartido' : ($i->dono_id === $fabio->id ? 'Fabio' : 'Joice'),
                    $this->brl((float) $i->preco_total), $this->brl((float) $i->juros),
                ])->values()->all());

        $this->newLine();
        $this->info('Pendências para revisar');
        $pendencias = Pendencia::orderBy('tipo')->orderBy('id')->get();
        $this->table(['Tipo', 'Origem', 'Mensagem'], $pendencias->map(fn ($p) => [$p->tipo, $p->origem, $p->mensagem])->all());
    }

    private function brl(float $valor): string
    {
        return 'R$ '.number_format($valor, 2, ',', '.');
    }
}
