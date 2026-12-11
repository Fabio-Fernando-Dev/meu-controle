<script setup lang="ts">
import type { ChartData, ChartOptions } from 'chart.js';
import { computed, ref } from 'vue';
import { Line } from 'vue-chartjs';
import { Button } from '@/components/ui/button';
import { useAppearance } from '@/composables/useAppearance';
import { data as formatarData, mesAno, moeda } from '@/lib/formato';
import { temas } from '@/lib/graficos';

export type HistoricoSaldo = {
    a: string;
    b: string;
    pontos: { mes: string; saldo: number; transferido: number }[];
    transferencias: { data: string; de: string; para: string; valor: number }[];
};

const props = defineProps<{ saldo: HistoricoSaldo }>();

const { resolvedAppearance } = useAppearance();
const tema = computed(() => temas[resolvedAppearance.value]);
const verTabela = ref(false);

/** saldo > 0: B deve a A. */
function frase(saldo: number): string {
    if (Math.abs(saldo) < 0.005) {
        return 'Tudo acertado';
    }

    const [devedor, credor] =
        saldo > 0
            ? [props.saldo.b, props.saldo.a]
            : [props.saldo.a, props.saldo.b];

    return `${devedor} deve ${moeda(Math.abs(saldo))} a ${credor}`;
}

const atual = computed(() => props.saldo.pontos.at(-1)?.saldo ?? 0);

const dados = computed<ChartData<'line'>>(() => {
    const t = tema.value;

    return {
        labels: props.saldo.pontos.map((p) => mesAno(p.mes)),
        datasets: [
            {
                label: 'Saldo',
                data: props.saldo.pontos.map((p) => p.saldo),
                borderColor: t.series[0],
                backgroundColor: t.series[0],
                borderWidth: 2,
                pointRadius: 0,
                pointHoverRadius: 5,
                pointHitRadius: 8,
            },
            {
                label: 'Mês com transferência',
                data: props.saldo.pontos.map((p) =>
                    p.transferido > 0 ? p.saldo : null,
                ),
                showLine: false,
                pointStyle: 'triangle',
                pointRadius: 6,
                pointHoverRadius: 8,
                backgroundColor: t.series[2],
                borderColor: t.superficie,
                borderWidth: 2,
            },
        ],
    };
});

const opcoes = computed<ChartOptions<'line'>>(() => {
    const t = tema.value;

    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        interaction: { mode: 'index', intersect: false },
        scales: {
            x: {
                grid: { display: false },
                border: { color: t.eixo },
                ticks: { color: t.texto, maxTicksLimit: 12 },
            },
            y: {
                border: { display: false },
                // Linha do zero (tudo acertado) mais forte que a grade.
                grid: {
                    color: (c) => (c.tick.value === 0 ? t.eixo : t.grade),
                    lineWidth: (c) => (c.tick.value === 0 ? 2 : 1),
                },
                ticks: {
                    color: t.texto,
                    callback: (v) =>
                        moeda(Math.abs(Number(v))).replace(/,00$/, ''),
                },
            },
        },
        plugins: {
            legend: {
                position: 'top',
                align: 'start',
                labels: {
                    color: t.texto,
                    usePointStyle: true,
                    boxWidth: 8,
                    boxHeight: 8,
                },
            },
            tooltip: {
                filter: (item) => item.raw !== null,
                callbacks: {
                    label: (c) => {
                        const p = props.saldo.pontos[c.dataIndex];

                        return c.datasetIndex === 0
                            ? frase(p.saldo)
                            : `Transferido no mês: ${moeda(p.transferido)}`;
                    },
                },
            },
        },
    };
});
</script>

<template>
    <section class="flex flex-col gap-3 rounded-xl border p-4">
        <div class="flex items-start justify-between gap-2">
            <div>
                <h2 class="font-medium">Saldo ao longo do tempo</h2>
                <p class="text-sm text-muted-foreground">
                    Fim de cada mês (o mês atual até hoje). Acima de zero:
                    {{ saldo.b }} deve a {{ saldo.a }}; abaixo:
                    {{ saldo.a }} deve a {{ saldo.b }}. Não depende dos filtros
                    acima.
                </p>
            </div>
            <Button
                v-if="saldo.pontos.length"
                variant="ghost"
                size="sm"
                @click="verTabela = !verTabela"
            >
                {{ verTabela ? 'Ver gráfico' : 'Ver tabela' }}
            </Button>
        </div>

        <p
            v-if="saldo.pontos.length === 0"
            class="py-8 text-center text-sm text-muted-foreground"
        >
            Nenhum lançamento ainda.
        </p>

        <template v-else>
            <p class="text-lg font-semibold">Hoje: {{ frase(atual) }}</p>

            <div class="grid gap-4 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    <div
                        v-if="verTabela"
                        class="max-h-80 overflow-y-auto text-sm tabular-nums"
                    >
                        <table class="w-full">
                            <tbody>
                                <tr
                                    v-for="p in [...saldo.pontos].reverse()"
                                    :key="p.mes"
                                    class="border-b last:border-0"
                                >
                                    <td class="py-1">{{ mesAno(p.mes) }}</td>
                                    <td class="py-1 text-right">
                                        {{ frase(p.saldo) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-else class="relative h-72">
                        <Line
                            :data="dados"
                            :options="opcoes"
                            aria-label="Saldo ao longo do tempo"
                        />
                    </div>
                </div>

                <div class="flex flex-col gap-1">
                    <h3 class="text-sm font-medium">Transferências</h3>
                    <p
                        v-if="saldo.transferencias.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        Nenhuma transferência.
                    </p>
                    <ul
                        v-else
                        class="max-h-72 overflow-y-auto text-sm tabular-nums"
                    >
                        <li
                            v-for="(t, i) in saldo.transferencias"
                            :key="i"
                            class="flex justify-between gap-2 border-b py-1 last:border-0"
                        >
                            <span>
                                {{ formatarData(t.data) }} · {{ t.de }} →
                                {{ t.para }}
                            </span>
                            <span>{{ moeda(t.valor) }}</span>
                        </li>
                    </ul>
                </div>
            </div>
        </template>
    </section>
</template>
