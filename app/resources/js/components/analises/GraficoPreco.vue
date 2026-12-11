<script setup lang="ts">
import type { ChartData, ChartOptions } from 'chart.js';
import { computed } from 'vue';
import { Line } from 'vue-chartjs';
import { useAppearance } from '@/composables/useAppearance';
import { data as formatarData, moeda } from '@/lib/formato';
import { temas } from '@/lib/graficos';

export type PontoPreco = {
    data: string;
    preco: number;
    local: string;
    quantidade: number;
};

const props = defineProps<{ pontos: PontoPreco[]; unidade: string }>();

const { resolvedAppearance } = useAppearance();
const tema = computed(() => temas[resolvedAppearance.value]);

/** "aaaa-mm-dd" → milissegundos (meio-dia, sem efeito de fuso). */
const tempo = (iso: string) => Date.parse(`${iso}T12:00:00`);
const isoDe = (ms: number) => {
    const d = new Date(ms);

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

const dados = computed<ChartData<'line'>>(() => ({
    datasets: [
        {
            label: 'Preço',
            data: props.pontos.map((p) => ({ x: tempo(p.data), y: p.preco })),
            borderColor: tema.value.series[0],
            backgroundColor: tema.value.series[0],
            borderWidth: 2,
            pointRadius: 4,
            pointHoverRadius: 6,
            pointBorderColor: tema.value.superficie,
            pointBorderWidth: 2,
            pointHitRadius: 10,
            // Pontos nas bordas do eixo não ficam cortados pela metade.
            clip: 8,
        },
    ],
}));

const UM_DIA = 86_400_000;

/** Com um ponto só, 15 dias de cada lado para o ponto não ficar na borda. */
const limites = computed(() => {
    const tempos = props.pontos.map((p) => tempo(p.data));
    const min = Math.min(...tempos);
    const max = Math.max(...tempos);

    return min === max
        ? { min: min - 15 * UM_DIA, max: max + 15 * UM_DIA }
        : { min, max };
});

const opcoes = computed<ChartOptions<'line'>>(() => {
    const t = tema.value;

    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        interaction: { mode: 'nearest', intersect: false },
        scales: {
            x: {
                type: 'linear',
                // Eixo do primeiro ao último ponto (sem folga fora do período).
                ...limites.value,
                grid: { display: false },
                border: { color: t.eixo },
                ticks: {
                    color: t.texto,
                    maxTicksLimit: 6,
                    callback: (v) => formatarData(isoDe(Number(v))),
                },
            },
            y: {
                beginAtZero: false,
                grid: { color: t.grade },
                border: { display: false },
                ticks: { color: t.texto, callback: (v) => moeda(Number(v)) },
            },
        },
        plugins: {
            legend: { display: false },
            tooltip: {
                callbacks: {
                    title: (itens) => {
                        const p = props.pontos[itens[0].dataIndex];

                        return `${formatarData(p.data)} · ${p.local}`;
                    },
                    label: (c) => {
                        const p = props.pontos[c.dataIndex];

                        return `${moeda(p.preco)} / ${props.unidade} (${p.quantidade.toLocaleString('pt-BR')} ${props.unidade})`;
                    },
                },
            },
        },
    };
});
</script>

<template>
    <div class="relative h-64">
        <Line :data="dados" :options="opcoes" aria-label="Histórico de preço" />
    </div>
</template>
