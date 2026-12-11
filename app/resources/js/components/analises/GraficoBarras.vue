<script setup lang="ts">
import type { ChartData, ChartOptions } from 'chart.js';
import { computed, ref } from 'vue';
import { Bar } from 'vue-chartjs';
import { Button } from '@/components/ui/button';
import { useAppearance } from '@/composables/useAppearance';
import { temas } from '@/lib/graficos';
import { moeda } from '@/lib/formato';

/** `cor`: posição fixa na paleta (a cor segue a série, não a ordem). */
export type Serie = { nome: string; valores: number[]; cor?: number };

/** Colunas a mais na tabela e linhas a mais na dica (um texto por rótulo). */
export type Extra = { titulo: string; valores: string[] };

const props = withDefaults(
    defineProps<{
        titulo: string;
        rotulos: string[];
        series: Serie[];
        /** Barras deitadas (rankings) em vez de colunas (tempo). */
        horizontal?: boolean;
        empilhado?: boolean;
        extras?: Extra[];
    }>(),
    { horizontal: false, empilhado: false, extras: () => [] },
);

const { resolvedAppearance } = useAppearance();
const tema = computed(() => temas[resolvedAppearance.value]);
const verTabela = ref(false);

const vazio = computed(() =>
    props.series.every((s) => s.valores.every((v) => v === 0)),
);

const dados = computed<ChartData<'bar'>>(() => ({
    labels: props.rotulos,
    datasets: props.series.map((s, i) => ({
        label: s.nome,
        data: s.valores,
        backgroundColor: tema.value.series[s.cor ?? i],
        // Só a ponta livre arredondada; borda na cor do fundo separa os segmentos.
        borderRadius: !props.empilhado || i === props.series.length - 1 ? 4 : 0,
        borderSkipped: 'start',
        borderWidth: props.empilhado ? { top: 2 } : 0,
        borderColor: tema.value.superficie,
        maxBarThickness: 28,
    })),
}));

const opcoes = computed<ChartOptions<'bar'>>(() => {
    const t = tema.value;
    const eixoValor = {
        stacked: props.empilhado,
        beginAtZero: true,
        grid: { color: t.grade },
        border: { display: false },
        ticks: {
            color: t.texto,
            callback: (v: string | number) =>
                moeda(Number(v)).replace(/,00$/, ''),
        },
    };
    const eixoRotulo = {
        stacked: props.empilhado,
        grid: { display: false },
        border: { color: t.eixo },
        ticks: { color: t.texto, autoSkip: !props.horizontal },
    };

    return {
        indexAxis: props.horizontal ? 'y' : 'x',
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        // O item é escolhido pelo eixo das categorias: vertical nas barras deitadas.
        interaction: {
            mode: 'index',
            intersect: false,
            axis: props.horizontal ? 'y' : 'x',
        },
        scales: props.horizontal
            ? { x: eixoValor, y: eixoRotulo }
            : { x: eixoRotulo, y: eixoValor },
        plugins: {
            legend: {
                display: props.series.length > 1,
                position: 'top',
                align: 'start',
                labels: {
                    color: t.texto,
                    boxWidth: 12,
                    boxHeight: 12,
                    useBorderRadius: true,
                    borderRadius: 2,
                },
            },
            tooltip: {
                callbacks: {
                    label: (c) =>
                        `${props.series.length > 1 ? `${c.dataset.label}: ` : ''}${moeda(c.parsed[props.horizontal ? 'x' : 'y'])}`,
                    afterLabel: (c) =>
                        props.extras.map(
                            (e) => `${e.titulo}: ${e.valores[c.dataIndex]}`,
                        ),
                    footer: (itens) =>
                        props.series.length > 1
                            ? `Total: ${moeda(itens.reduce((s, i) => s + (i.parsed[props.horizontal ? 'x' : 'y'] ?? 0), 0))}`
                            : '',
                },
            },
        },
    };
});

const altura = computed(() =>
    props.horizontal
        ? `${Math.max(160, props.rotulos.length * 30 + 40)}px`
        : '280px',
);

const totais = computed(() =>
    props.rotulos.map((_, i) =>
        props.series.reduce((s, serie) => s + (serie.valores[i] ?? 0), 0),
    ),
);
</script>

<template>
    <section class="flex flex-col gap-3 rounded-xl border p-4">
        <div class="flex items-center justify-between gap-2">
            <h2 class="font-medium">{{ titulo }}</h2>
            <Button
                v-if="!vazio"
                variant="ghost"
                size="sm"
                @click="verTabela = !verTabela"
            >
                {{ verTabela ? 'Ver gráfico' : 'Ver tabela' }}
            </Button>
        </div>

        <p v-if="vazio" class="py-8 text-center text-sm text-muted-foreground">
            Nenhum gasto no período.
        </p>

        <div v-else-if="verTabela" class="overflow-x-auto">
            <table class="tabela-dados w-full text-sm tabular-nums">
                <thead class="text-muted-foreground">
                    <tr class="border-b">
                        <th class="py-1 text-left font-normal"></th>
                        <th
                            v-for="s in series"
                            :key="s.nome"
                            class="py-1 text-right font-normal"
                        >
                            {{ series.length > 1 ? s.nome : 'Valor' }}
                        </th>
                        <th
                            v-if="series.length > 1"
                            class="py-1 text-right font-normal"
                        >
                            Total
                        </th>
                        <th
                            v-for="e in extras"
                            :key="e.titulo"
                            class="py-1 text-right font-normal"
                        >
                            {{ e.titulo }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(r, i) in rotulos"
                        :key="r"
                        class="border-b last:border-0"
                    >
                        <td class="py-1">{{ r }}</td>
                        <td
                            v-for="s in series"
                            :key="s.nome"
                            class="py-1 text-right"
                        >
                            {{ moeda(s.valores[i]) }}
                        </td>
                        <td v-if="series.length > 1" class="py-1 text-right">
                            {{ moeda(totais[i]) }}
                        </td>
                        <td
                            v-for="e in extras"
                            :key="e.titulo"
                            class="py-1 text-right"
                        >
                            {{ e.valores[i] }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-else :style="{ height: altura }" class="relative">
            <Bar :data="dados" :options="opcoes" :aria-label="titulo" />
        </div>
    </section>
</template>
