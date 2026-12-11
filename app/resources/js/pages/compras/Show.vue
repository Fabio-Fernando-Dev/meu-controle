<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import ConfirmarExclusao from '@/components/ConfirmarExclusao.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { usePessoas } from '@/composables/usePessoas';
import { data, dataHora, mesAno, moeda, numero } from '@/lib/formato';
import { destroy, edit, index } from '@/routes/compras';
import type { ResumoCompra } from '@/types';

type Item = {
    id: number;
    produto: string;
    categoria: string | null;
    unidade: string | null;
    quant_embalagem: number;
    num_embalagens: number;
    preco_embalagem: number;
    preco_unitario: number | null;
    preco_total: number;
    desconto: number;
    juros: number;
    divisao: string;
    observacao: string | null;
};

type Retrato = {
    data: string;
    local: string | null;
    pago_por: string | null;
    parcelas: string | null;
    observacao: string | null;
    itens: {
        produto: string;
        quantidade: string;
        preco_embalagem: number;
        divisao: string;
    }[];
};

const props = defineProps<{
    compra: ResumoCompra & {
        valor_total_parcelado: string | null;
        observacao: string | null;
        criado_por: string | null;
        itens_lista: Item[];
        partes: { nome: string; valor: number }[];
        parcelas: { numero: number; vencimento: string; valor: number }[];
        pode_editar: boolean;
    };
    historico: {
        id: number;
        quem: string;
        acao: 'criou' | 'alterou' | 'excluiu';
        quando: string;
        antes: Retrato | null;
        depois: Retrato | null;
    }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Compras', href: index() }],
    },
});

const { rotuloDivisao } = usePessoas();

const somas = computed(() => {
    const itens = props.compra.itens_lista;

    return {
        vista: itens.reduce((s, i) => s + i.preco_total, 0),
        desconto: itens.reduce((s, i) => s + i.desconto, 0),
        juros: itens.reduce((s, i) => s + i.juros, 0),
    };
});

const rotulos: Record<string, string> = {
    data: 'Data',
    local: 'Local',
    pago_por: 'Pago por',
    parcelas: 'Parcelamento',
    observacao: 'Observação',
};

function linhaItem(i: Retrato['itens'][number]) {
    return `${i.produto} (${i.quantidade}, ${moeda(i.preco_embalagem)}, ${i.divisao})`;
}

/** Diferenças legíveis entre dois retratos. */
function mudancas(antes: Retrato | null, depois: Retrato | null): string[] {
    if (!antes || !depois) {
        return [];
    }

    const linhas: string[] = [];

    for (const [campo, rotulo] of Object.entries(rotulos)) {
        const a = antes[campo as keyof Retrato] as string | null;
        const d = depois[campo as keyof Retrato] as string | null;

        if (a !== d) {
            const fmt = (v: string | null) =>
                v ? (campo === 'data' ? data(v) : v) : '—';
            linhas.push(`${rotulo}: ${fmt(a)} → ${fmt(d)}`);
        }
    }

    const itensAntes = antes.itens.map(linhaItem);
    const itensDepois = depois.itens.map(linhaItem);
    itensAntes
        .filter((i) => !itensDepois.includes(i))
        .forEach((i) => linhas.push(`− ${i}`));
    itensDepois
        .filter((i) => !itensAntes.includes(i))
        .forEach((i) => linhas.push(`+ ${i}`));

    return linhas;
}
</script>

<template>
    <Head :title="`Compra em ${compra.local ?? 'local não informado'}`" />

    <div class="flex flex-1 flex-col gap-6 p-4 lg:max-w-4xl">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold">
                    {{ compra.local ?? 'Sem local' }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ data(compra.data) }} · pago por {{ compra.pago_por }}
                    <template
                        v-if="
                            compra.criado_por &&
                            compra.criado_por !== compra.pago_por
                        "
                    >
                        · lançado por {{ compra.criado_por }}
                    </template>
                </p>
                <div class="mt-1 flex gap-1.5">
                    <Badge v-if="compra.pessoal" variant="secondary"
                        >Gasto pessoal</Badge
                    >
                    <Badge v-if="compra.parcelas_total" variant="outline">
                        {{ compra.parcelas_total }}x
                    </Badge>
                    <Badge
                        v-if="compra.origem === 'importacao'"
                        variant="outline"
                        >Importada</Badge
                    >
                </div>
            </div>
            <div v-if="compra.pode_editar" class="flex gap-2">
                <Button variant="outline" as-child>
                    <Link :href="edit(compra.id)">Editar</Link>
                </Button>
                <ConfirmarExclusao
                    :url="destroy(compra.id).url"
                    titulo="Excluir esta compra?"
                    descricao="A compra, os itens e as parcelas serão apagados e o saldo recalculado. A exclusão fica registrada no histórico."
                >
                    <Button variant="outline" class="text-destructive"
                        >Excluir</Button
                    >
                </ConfirmarExclusao>
            </div>
            <p v-else class="max-w-xs text-xs text-muted-foreground">
                Esta compra tem itens pessoais de {{ compra.pago_por }}; só
                {{ compra.pago_por }} pode editá-la.
            </p>
        </div>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead
                    class="bg-muted/50 text-left text-xs text-muted-foreground"
                >
                    <tr>
                        <th class="px-3 py-2">Produto</th>
                        <th class="px-3 py-2 text-right">Quantidade</th>
                        <th class="px-3 py-2 text-right">Preço/emb.</th>
                        <th class="px-3 py-2 text-right">Total</th>
                        <th class="px-3 py-2">Divisão</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="i in compra.itens_lista" :key="i.id">
                        <td class="px-3 py-2">
                            <div class="font-medium">{{ i.produto }}</div>
                            <div class="text-xs text-muted-foreground">
                                {{ i.categoria }}
                                <template v-if="i.observacao">
                                    · {{ i.observacao }}</template
                                >
                            </div>
                        </td>
                        <td
                            class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                        >
                            {{ numero(i.quant_embalagem) }} {{ i.unidade }}
                            <template v-if="i.num_embalagens !== 1">
                                × {{ numero(i.num_embalagens) }}
                            </template>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ moeda(i.preco_embalagem) }}
                            <div
                                v-if="
                                    i.preco_unitario !== null &&
                                    i.quant_embalagem !== 1
                                "
                                class="text-xs text-muted-foreground"
                            >
                                {{ moeda(i.preco_unitario) }}/{{ i.unidade }}
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ moeda(i.preco_total) }}
                            <div
                                v-if="i.desconto || i.juros"
                                class="text-xs text-muted-foreground"
                            >
                                <template v-if="i.desconto"
                                    >−{{ moeda(i.desconto) }}</template
                                >
                                <template v-if="i.juros">
                                    {{ i.juros > 0 ? '+' : '−'
                                    }}{{
                                        moeda(Math.abs(i.juros))
                                    }}
                                    juros</template
                                >
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            {{ rotuloDivisao(i.divisao) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <dl class="grid grid-cols-2 gap-y-1 rounded-xl border p-4 text-sm">
                <dt class="text-muted-foreground">Itens à vista</dt>
                <dd class="text-right tabular-nums">
                    {{ moeda(somas.vista) }}
                </dd>
                <template v-if="somas.desconto">
                    <dt class="text-muted-foreground">Desconto</dt>
                    <dd class="text-right tabular-nums">
                        −{{ moeda(somas.desconto) }}
                    </dd>
                </template>
                <template v-if="somas.juros">
                    <dt class="text-muted-foreground">Juros do parcelamento</dt>
                    <dd class="text-right tabular-nums">
                        {{ moeda(somas.juros) }}
                    </dd>
                </template>
                <dt class="font-medium">Total</dt>
                <dd class="text-right font-medium tabular-nums">
                    {{ moeda(compra.total) }}
                </dd>
                <template v-for="p in compra.partes" :key="p.nome">
                    <dt class="text-muted-foreground">Parte de {{ p.nome }}</dt>
                    <dd class="text-right tabular-nums">
                        {{ moeda(p.valor) }}
                    </dd>
                </template>
            </dl>

            <div
                v-if="compra.parcelas.length"
                class="rounded-xl border p-4 text-sm"
            >
                <div class="mb-2 font-medium">Parcelas</div>
                <ul class="grid grid-cols-2 gap-x-4 gap-y-1">
                    <li
                        v-for="p in compra.parcelas"
                        :key="p.numero"
                        class="flex justify-between tabular-nums"
                    >
                        <span class="text-muted-foreground"
                            >{{ p.numero }}ª · {{ mesAno(p.vencimento) }}</span
                        >
                        <span>{{ moeda(p.valor) }}</span>
                    </li>
                </ul>
            </div>
        </div>

        <p v-if="compra.observacao" class="text-sm">
            <span class="text-muted-foreground">Observação:</span>
            {{ compra.observacao }}
        </p>

        <div v-if="historico.length">
            <h2 class="mb-2 font-medium">Histórico</h2>
            <ul class="space-y-2 text-sm">
                <li
                    v-for="h in historico"
                    :key="h.id"
                    class="rounded-lg border px-3 py-2"
                >
                    <div>
                        <span class="font-medium">{{ h.quem }}</span>
                        {{ h.acao }} em {{ dataHora(h.quando) }}
                    </div>
                    <ul
                        v-if="h.acao === 'alterou'"
                        class="mt-1 text-xs text-muted-foreground"
                    >
                        <li
                            v-for="(m, k) in mudancas(h.antes, h.depois)"
                            :key="k"
                        >
                            {{ m }}
                        </li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</template>
