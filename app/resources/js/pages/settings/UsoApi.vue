<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { dataHora, mesAno, moeda, numero } from '@/lib/formato';
import { edit } from '@/routes/uso-api';

type Resumo = { leituras: number; usd: number; brl: number };

defineProps<{
    cotacao: number;
    mes: Resumo & { por_tipo: Record<string, Resumo> };
    meses: (Resumo & { mes: string })[];
    ultimas: {
        id: number;
        quando: string | null;
        tipo: string;
        quem: string | null;
        modelo: string;
        tokens_entrada: number;
        tokens_saida: number;
        usd: number;
        brl: number;
    }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Uso da API', href: edit() }],
    },
});

const nomesTipo: Record<string, string> = {
    foto: 'Foto',
    audio: 'Áudio',
    texto: 'Texto',
};

const dolar = new Intl.NumberFormat('pt-BR', {
    style: 'currency',
    currency: 'USD',
    maximumFractionDigits: 4,
});
</script>

<template>
    <Head title="Uso da API" />

    <div class="space-y-8">
        <Heading
            variant="small"
            title="Uso da API do Claude"
            :description="`Leituras de foto e áudio da casa toda. Cotação usada: ${moeda(cotacao)} por dólar (USD_BRL no .env).`"
        />

        <p v-if="ultimas.length === 0" class="text-sm text-muted-foreground">
            Nenhuma leitura pelo Claude ainda.
        </p>

        <template v-else>
            <section class="space-y-2">
                <h3 class="text-sm font-medium">Este mês</h3>
                <div class="rounded-xl border p-4">
                    <p class="text-2xl font-semibold">{{ moeda(mes.brl) }}</p>
                    <p class="text-sm text-muted-foreground">
                        {{ dolar.format(mes.usd) }} ·
                        {{ mes.leituras }}
                        {{ mes.leituras === 1 ? 'leitura' : 'leituras' }}
                    </p>
                    <ul
                        v-if="Object.keys(mes.por_tipo).length"
                        class="mt-3 space-y-1 text-sm"
                    >
                        <li
                            v-for="(r, tipo) in mes.por_tipo"
                            :key="tipo"
                            class="flex justify-between"
                        >
                            <span
                                >{{ nomesTipo[tipo] ?? tipo }} ({{
                                    r.leituras
                                }})</span
                            >
                            <span>{{ moeda(r.brl) }}</span>
                        </li>
                    </ul>
                </div>
            </section>

            <section class="space-y-2">
                <h3 class="text-sm font-medium">Últimos 6 meses</h3>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground">
                        <tr>
                            <th class="py-1 font-normal">Mês</th>
                            <th class="py-1 text-right font-normal">
                                Leituras
                            </th>
                            <th class="py-1 text-right font-normal">US$</th>
                            <th class="py-1 text-right font-normal">R$</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="m in meses" :key="m.mes" class="border-t">
                            <td class="py-1">{{ mesAno(m.mes) }}</td>
                            <td class="py-1 text-right">{{ m.leituras }}</td>
                            <td class="py-1 text-right">
                                {{ dolar.format(m.usd) }}
                            </td>
                            <td class="py-1 text-right">{{ moeda(m.brl) }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <section class="space-y-2">
                <h3 class="text-sm font-medium">Últimas leituras</h3>
                <ul class="divide-y rounded-xl border text-sm">
                    <li
                        v-for="u in ultimas"
                        :key="u.id"
                        class="flex justify-between gap-3 p-3"
                    >
                        <div>
                            <p>
                                {{ nomesTipo[u.tipo] ?? u.tipo }}
                                <span
                                    v-if="u.quem"
                                    class="text-muted-foreground"
                                    >· {{ u.quem }}</span
                                >
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ u.quando ? dataHora(u.quando) : '' }} ·
                                {{ u.modelo }} ·
                                {{ numero(u.tokens_entrada) }} +
                                {{ numero(u.tokens_saida) }} tokens
                            </p>
                        </div>
                        <div class="shrink-0 text-right">
                            <p>{{ moeda(u.brl) }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ dolar.format(u.usd) }}
                            </p>
                        </div>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
