<script setup lang="ts">
import { ChevronDown, ChevronRight, TriangleAlert } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { data as formatarData, normalizar, numero } from '@/lib/formato';

export type Ritmo = {
    produto_id: number;
    nome: string;
    unidade: string;
    intervalo_dias: number | null;
    por_mes: number | null;
    ultima: string;
    proxima: string | null;
    dias_para_proxima: number | null;
    /** Sem compra há mais que o dobro do intervalo: provavelmente deixou de ser comprado. */
    parado: boolean;
    compras: { data: string; quantidade: number; local: string }[];
};

const props = defineProps<{ ritmo: Ritmo[] }>();

const busca = ref('');
const aberto = ref<number | null>(null);
const verParados = ref(false);

const filtrados = computed(() => {
    const termo = normalizar(busca.value.trim());

    return termo
        ? props.ritmo.filter((r) => normalizar(r.nome).includes(termo))
        : props.ritmo;
});

const parados = computed(() => filtrados.value.filter((r) => r.parado));

/** Ativos sempre; parados (já no fim, vindos do servidor) só com o grupo aberto. */
const linhas = computed(() =>
    filtrados.value.filter((r) => !r.parado || verParados.value),
);

const atrasados = computed(
    () =>
        props.ritmo.filter(
            (r) =>
                !r.parado &&
                r.dias_para_proxima !== null &&
                r.dias_para_proxima < 0,
        ).length,
);

function quando(dias: number): string {
    if (dias === 0) {
        return 'hoje';
    }

    const n = Math.abs(dias);
    const texto = `${n} ${n === 1 ? 'dia' : 'dias'}`;

    return dias < 0 ? `atrasada há ${texto}` : `em ${texto}`;
}

function alternar(id: number) {
    aberto.value = aberto.value === id ? null : id;
}
</script>

<template>
    <section class="flex flex-col gap-3 rounded-xl border p-4">
        <div>
            <h2 class="font-medium">Ritmo de consumo</h2>
            <p class="text-sm text-muted-foreground">
                Produtos acompanhados, pelas últimas compras (até 7 dias de
                compra). Não depende dos filtros acima.
                <template v-if="atrasados > 0">
                    {{ atrasados }}
                    {{
                        atrasados === 1
                            ? 'compra prevista já passou'
                            : 'compras previstas já passaram'
                    }}.
                </template>
            </p>
        </div>

        <p
            v-if="ritmo.length === 0"
            class="py-8 text-center text-sm text-muted-foreground"
        >
            Nenhum produto acompanhado com compras.
        </p>

        <template v-else>
            <Input
                v-model="busca"
                placeholder="Filtrar produto"
                class="max-w-md"
            />

            <div class="overflow-x-auto">
                <table class="tabela-dados w-full text-sm tabular-nums">
                    <thead class="text-muted-foreground">
                        <tr class="border-b">
                            <th class="py-1 text-left font-normal">Produto</th>
                            <th class="py-1 text-right font-normal">A cada</th>
                            <th class="py-1 text-right font-normal">Por mês</th>
                            <th class="py-1 text-right font-normal">Última</th>
                            <th class="py-1 text-right font-normal">Próxima</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="r in linhas" :key="r.produto_id">
                            <tr
                                v-if="r === parados[0]"
                                class="border-b bg-muted/30"
                            >
                                <td
                                    colspan="5"
                                    class="py-1.5 text-muted-foreground"
                                >
                                    Parados: sem compra há mais que o dobro do
                                    intervalo de costume
                                </td>
                            </tr>
                            <tr
                                class="cursor-pointer border-b hover:bg-muted/50"
                                :aria-expanded="aberto === r.produto_id"
                                @click="alternar(r.produto_id)"
                            >
                                <td class="py-1.5">
                                    <span class="flex items-center gap-1">
                                        <component
                                            :is="
                                                aberto === r.produto_id
                                                    ? ChevronDown
                                                    : ChevronRight
                                            "
                                            class="size-4 shrink-0 text-muted-foreground"
                                        />
                                        {{ r.nome }}
                                    </span>
                                </td>
                                <template v-if="r.intervalo_dias !== null">
                                    <td class="py-1.5 text-right">
                                        {{ numero(r.intervalo_dias) }} dias
                                    </td>
                                    <td class="py-1.5 text-right">
                                        {{ numero(r.por_mes) }} {{ r.unidade }}
                                    </td>
                                </template>
                                <td
                                    v-else
                                    colspan="2"
                                    class="py-1.5 text-right text-muted-foreground"
                                >
                                    dados insuficientes
                                </td>
                                <td class="py-1.5 text-right">
                                    {{ formatarData(r.ultima) }}
                                </td>
                                <td class="py-1.5 text-right">
                                    <template
                                        v-if="
                                            r.proxima &&
                                            r.dias_para_proxima !== null
                                        "
                                    >
                                        <span
                                            v-if="
                                                r.dias_para_proxima < 0 &&
                                                !r.parado
                                            "
                                            class="inline-flex items-center gap-1 font-medium text-amber-700 dark:text-amber-400"
                                        >
                                            <TriangleAlert class="size-4" />
                                            {{ quando(r.dias_para_proxima) }}
                                        </span>
                                        <span v-else>
                                            {{ quando(r.dias_para_proxima) }}
                                        </span>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            {{ formatarData(r.proxima) }}
                                        </span>
                                    </template>
                                    <span v-else class="text-muted-foreground"
                                        >—</span
                                    >
                                </td>
                            </tr>
                            <tr v-if="aberto === r.produto_id" class="border-b">
                                <td colspan="5" class="bg-muted/30 px-6 py-2">
                                    <ul class="grid gap-0.5">
                                        <li
                                            v-for="c in r.compras"
                                            :key="c.data"
                                            class="flex justify-between gap-4"
                                        >
                                            <span>
                                                {{ formatarData(c.data) }} ·
                                                {{ c.local }}
                                            </span>
                                            <span>
                                                {{ numero(c.quantidade) }}
                                                {{ r.unidade }}
                                            </span>
                                        </li>
                                    </ul>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <Button
                v-if="parados.length > 0"
                variant="ghost"
                size="sm"
                class="self-start"
                @click="verParados = !verParados"
            >
                {{
                    verParados
                        ? 'Esconder parados'
                        : `Mostrar ${parados.length} ${parados.length === 1 ? 'produto parado' : 'produtos parados'}`
                }}
            </Button>
        </template>
    </section>
</template>
