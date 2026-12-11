<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { dataHora, moeda } from '@/lib/formato';
import { create } from '@/routes/compras';
import { index, reabrir, resolver } from '@/routes/pendencias';

type Pendencia = {
    id: number;
    tipo:
        | 'produto_conflitante'
        | 'quase_duplicado'
        | 'parcelado_sem_compra'
        | 'linha_incompleta'
        | string;
    variante: 'item' | 'reembolso' | null;
    origem: string;
    mensagem: string;
    dados: Record<string, any>;
    privada: boolean;
    produto_atual: {
        nome: string;
        categoria: string | null;
        unidade: string;
    } | null;
    resolvida_em: string | null;
    resolvida_por: string | null;
    resolucao: string | null;
};

const props = defineProps<{
    pendencias: Pendencia[];
    resolvidas: boolean;
    contagem: { abertas: number; resolvidas: number };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Pendências', href: index() }],
    },
});

const titulos: Record<string, string> = {
    produto_conflitante: 'Produto com cadastro diferente nas planilhas',
    quase_duplicado: 'Possível lançamento repetido',
    parcelado_sem_compra: 'Parcelamento sem a compra',
    linha_incompleta: 'Linha incompleta',
};

const resolucoes: Record<string, string> = {
    manter: 'mantido como estava',
    usar_alternativa: 'produto alterado',
    lancar_reembolso: 'reembolso lançado',
    lancada: 'compra lançada',
    descartar: 'descartada',
};

const grupos = computed(() => {
    const mapa = new Map<string, Pendencia[]>();

    for (const p of props.pendencias) {
        mapa.set(p.tipo, [...(mapa.get(p.tipo) ?? []), p]);
    }

    return [...mapa.entries()];
});

const ocupada = ref<number | null>(null);

function agir(p: Pendencia, acao: string) {
    router.post(
        resolver(p.id).url,
        { acao },
        {
            preserveScroll: true,
            onStart: () => (ocupada.value = p.id),
            onFinish: () => (ocupada.value = null),
        },
    );
}

function voltar(p: Pendencia) {
    router.post(reabrir(p.id).url, {}, { preserveScroll: true });
}

/** Parcelamento sem data válida não tem o que preencher. */
function podeLancar(p: Pendencia): boolean {
    return p.tipo !== 'parcelado_sem_compra' || !!p.dados.data;
}
</script>

<template>
    <Head title="Pendências" />

    <div class="flex flex-1 flex-col gap-4 p-4 lg:max-w-4xl">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-xl font-semibold">Pendências</h1>
            <div class="flex gap-1 rounded-lg bg-muted p-1 text-sm">
                <Link
                    :href="index()"
                    :class="[
                        'rounded-md px-3 py-1',
                        !resolvidas
                            ? 'bg-background shadow-sm'
                            : 'text-muted-foreground',
                    ]"
                >
                    Abertas ({{ contagem.abertas }})
                </Link>
                <Link
                    :href="index({ query: { resolvidas: 1 } })"
                    :class="[
                        'rounded-md px-3 py-1',
                        resolvidas
                            ? 'bg-background shadow-sm'
                            : 'text-muted-foreground',
                    ]"
                >
                    Resolvidas ({{ contagem.resolvidas }})
                </Link>
            </div>
        </div>

        <p
            v-if="pendencias.length === 0"
            class="rounded-xl border px-4 py-8 text-center text-sm text-muted-foreground"
        >
            {{
                resolvidas
                    ? 'Nenhuma pendência resolvida ainda.'
                    : 'Nada para revisar. 🎉'
            }}
        </p>

        <section
            v-for="[tipo, lista] in grupos"
            :key="tipo"
            class="flex flex-col gap-2"
        >
            <h2 class="font-medium">
                {{ titulos[tipo] ?? tipo }}
                <span class="text-muted-foreground">({{ lista.length }})</span>
            </h2>

            <article
                v-for="p in lista"
                :key="p.id"
                class="flex flex-col gap-3 rounded-xl border p-4 text-sm"
            >
                <div>
                    <p>{{ p.mensagem }}</p>
                    <p
                        class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground"
                    >
                        <span>{{ p.origem }}</span>
                        <Badge v-if="p.privada" variant="secondary"
                            >só você vê</Badge
                        >
                        <template v-if="p.resolvida_em">
                            ·
                            {{ resolucoes[p.resolucao ?? ''] ?? p.resolucao }}
                            por {{ p.resolvida_por }} em
                            {{ dataHora(p.resolvida_em) }}
                        </template>
                    </p>
                </div>

                <!-- Detalhes de cada tipo -->
                <dl
                    v-if="p.tipo === 'produto_conflitante' && p.produto_atual"
                    class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-0.5 text-xs"
                >
                    <dt class="text-muted-foreground">Atual</dt>
                    <dd>
                        {{ p.produto_atual.categoria }} /
                        {{ p.produto_atual.unidade }}
                    </dd>
                    <dt class="text-muted-foreground">A outra</dt>
                    <dd>
                        {{ p.dados.alternativa.categoria }} /
                        {{ p.dados.alternativa.unidade }}
                    </dd>
                </dl>
                <dl
                    v-else-if="p.variante === 'item'"
                    class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-0.5 text-xs"
                >
                    <dt class="text-muted-foreground">Na casa</dt>
                    <dd>
                        {{ p.dados.casa.produto }} ·
                        {{ moeda(p.dados.casa.total) }} ·
                        {{ p.dados.casa.divisao }}
                    </dd>
                    <dt class="text-muted-foreground">Na pessoal</dt>
                    <dd>
                        {{ p.dados.pessoal.produto }} ·
                        {{ moeda(p.dados.pessoal.total) }} ·
                        {{ p.dados.pessoal.divisao }}
                    </dd>
                </dl>

                <!-- Ações -->
                <div v-if="!p.resolvida_em" class="flex flex-wrap gap-2">
                    <template v-if="p.tipo === 'produto_conflitante'">
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="ocupada === p.id"
                            @click="agir(p, 'manter')"
                        >
                            Manter como está
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="ocupada === p.id"
                            @click="agir(p, 'usar_alternativa')"
                        >
                            Usar {{ p.dados.alternativa.categoria }} /
                            {{ p.dados.alternativa.unidade }}
                        </Button>
                    </template>

                    <template v-else-if="p.variante === 'reembolso'">
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="ocupada === p.id"
                            @click="agir(p, 'manter')"
                        >
                            Era um só
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="ocupada === p.id"
                            @click="agir(p, 'lancar_reembolso')"
                        >
                            Lançar este também ({{
                                moeda(Math.abs(p.dados.total))
                            }})
                        </Button>
                    </template>

                    <template v-else-if="p.variante === 'item'">
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="ocupada === p.id"
                            @click="agir(p, 'manter')"
                        >
                            Manter só o da casa
                        </Button>
                        <Button size="sm" variant="outline" as-child>
                            <Link :href="create({ query: { pendencia: p.id } })"
                                >Lançar o pessoal…</Link
                            >
                        </Button>
                    </template>

                    <template v-else>
                        <Button
                            size="sm"
                            variant="outline"
                            :disabled="ocupada === p.id"
                            @click="agir(p, 'descartar')"
                        >
                            Descartar
                        </Button>
                        <Button
                            v-if="podeLancar(p)"
                            size="sm"
                            variant="outline"
                            as-child
                        >
                            <Link :href="create({ query: { pendencia: p.id } })"
                                >Lançar compra…</Link
                            >
                        </Button>
                    </template>
                </div>
                <div v-else>
                    <Button size="sm" variant="ghost" @click="voltar(p)"
                        >Reabrir</Button
                    >
                </div>
            </article>
        </section>
    </div>
</template>
