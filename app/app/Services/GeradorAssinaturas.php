<?php

namespace App\Services;

use App\Models\Assinatura;
use App\Models\Envio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Cria, para cada assinatura ativa, um envio "aguardando revisão" por mês que chegou ao dia de cobrança. */
class GeradorAssinaturas
{
    /** Quantos meses atrás, no máximo, um lançamento esquecido é gerado. */
    public const MESES_ATRAS = 12;

    /** @return int quantos envios foram criados */
    public function gerar(?CarbonInterface $hoje = null): int
    {
        $hoje = CarbonImmutable::parse($hoje ?? now())->startOfDay();
        $criados = 0;

        foreach (Assinatura::where('ativa', true)->get() as $assinatura) {
            if (self::datasPendentes($assinatura, $hoje) === []) {
                continue;
            }

            $criados += DB::transaction(function () use ($assinatura, $hoje) {
                // Relê travando o registro: duas aberturas do painel ao mesmo tempo não duplicam.
                $a = Assinatura::with('produto', 'local')->lockForUpdate()->find($assinatura->id);
                if ($a === null || ! $a->ativa || $a->produto === null) {
                    return 0;
                }

                $datas = self::datasPendentes($a, $hoje);
                foreach ($datas as $data) {
                    Envio::create([
                        'tipo' => 'assinatura',
                        'status' => Envio::AGUARDANDO_REVISAO,
                        'enviado_por_id' => $a->pago_por_id,
                        'pago_por_id' => $a->pago_por_id,
                        'dono_padrao_id' => $a->dono_id,
                        'dados_extraidos' => [
                            'fonte' => 'assinatura',
                            'assinatura_id' => $a->id,
                            'data' => $data->toDateString(),
                            'local' => $a->local?->nome,
                            'cnpj' => null,
                            'chave_nfce' => null,
                            'desconto' => 0,
                            'itens' => [[
                                'descricao' => $a->produto->nome,
                                'produto_id' => $a->produto_id,
                                'quantidade' => 1,
                                'unidade' => $a->produto->unidade,
                                'preco_total' => (float) $a->valor,
                            ]],
                            'avisos' => [],
                        ],
                    ]);
                    $a->ultimo_lancamento = $data;
                }
                $a->save();

                return count($datas);
            });
        }

        return $criados;
    }

    /**
     * Datas de cobrança ainda não lançadas, do mês seguinte ao último lançamento até hoje
     * (sem último lançamento: só o mês atual; no máximo MESES_ATRAS meses; nunca antes do início).
     * Dia que não existe no mês (31 em fevereiro) vai para o último dia do mês.
     *
     * @return list<CarbonImmutable>
     */
    public static function datasPendentes(Assinatura $a, CarbonInterface $hoje): array
    {
        $hoje = CarbonImmutable::parse($hoje)->startOfDay();
        $inicio = CarbonImmutable::parse($a->inicio)->startOfDay();
        $mesAtual = $hoje->startOfMonth();

        $mes = $a->ultimo_lancamento ? CarbonImmutable::parse($a->ultimo_lancamento)->startOfMonth()->addMonth() : $mesAtual;
        $mes = max($mes, $inicio->startOfMonth(), $mesAtual->subMonths(self::MESES_ATRAS - 1));

        $datas = [];
        for (; $mes <= $mesAtual; $mes = $mes->addMonth()) {
            $data = $mes->setDay(min($a->dia_mes, $mes->daysInMonth));
            if ($data <= $hoje && $data >= $inicio) {
                $datas[] = $data;
            }
        }

        return $datas;
    }
}
