<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import GraficoBarras from '@/components/analises/GraficoBarras.vue';
import { data as formatarData, mesAno, moeda } from '@/lib/formato';
import { show } from '@/routes/compras';

export type DadosCompromissos = {
    meses: { mes: string; valor: number }[];
    compras: {
        id: number;
        data: string;
        local: string;
        descricao: string;
        parcelas: number;
        pagas: number;
        valor_parcela: number;
        falta: number;
        ultima: string;
    }[];
};

const props = defineProps<{
    compromissos: DadosCompromissos;
    /** Texto da visão escolhida no filtro ("minha parte" / "o que eu pago"). */
    visao: string;
}>();

const total = computed(() =>
    props.compromissos.compras.reduce((s, c) => s + c.falta, 0),
);
</script>

<template>
    <section class="flex flex-col gap-4 rounded-xl border p-4">
        <div>
            <h2 class="font-medium">Compromissos futuros</h2>
            <p class="text-sm text-muted-foreground">
                Parcelas que vencem depois de hoje ({{ visao }}). Seguem os
                filtros de valores e de casa/pessoal; o período não se aplica.
            </p>
        </div>

        <p
            v-if="compromissos.compras.length === 0"
            class="py-8 text-center text-sm text-muted-foreground"
        >
            Nenhuma parcela a vencer.
        </p>

        <template v-else>
            <p class="text-lg font-semibold">
                Falta pagar {{ moeda(total) }} em
                {{ compromissos.compras.length }}
                {{
                    compromissos.compras.length === 1
                        ? 'compra parcelada'
                        : 'compras parceladas'
                }}
            </p>

            <GraficoBarras
                titulo="Parcelas por mês"
                :rotulos="compromissos.meses.map((m) => mesAno(m.mes))"
                :series="[
                    {
                        nome: 'Parcelas',
                        valores: compromissos.meses.map((m) => m.valor),
                    },
                ]"
            />

            <div class="overflow-x-auto">
                <table class="tabela-dados w-full text-sm tabular-nums">
                    <thead class="text-muted-foreground">
                        <tr class="border-b">
                            <th class="py-1 text-left font-normal">Compra</th>
                            <th class="py-1 text-right font-normal">
                                Parcelas
                            </th>
                            <th class="py-1 text-right font-normal">Próxima</th>
                            <th class="py-1 text-right font-normal">Falta</th>
                            <th class="py-1 text-right font-normal">Termina</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="c in compromissos.compras"
                            :key="c.id"
                            class="border-b last:border-0"
                        >
                            <td class="py-1.5">
                                <Link
                                    :href="show(c.id)"
                                    class="font-medium hover:underline"
                                >
                                    {{ c.local }}
                                </Link>
                                <span
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{ formatarData(c.data) }} ·
                                    {{ c.descricao }}
                                </span>
                            </td>
                            <td class="py-1.5 text-right">
                                {{ c.pagas }} de {{ c.parcelas }}
                            </td>
                            <td class="py-1.5 text-right">
                                {{ moeda(c.valor_parcela) }}
                            </td>
                            <td class="py-1.5 text-right">
                                {{ moeda(c.falta) }}
                            </td>
                            <td class="py-1.5 text-right">
                                {{ mesAno(c.ultima) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </section>
</template>
