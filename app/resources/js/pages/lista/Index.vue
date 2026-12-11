<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { FileDown, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Autocompletar from '@/components/Autocompletar.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { data, lerNumero, moeda, numero, paraCampo } from '@/lib/formato';
import {
    destroy,
    index,
    pdf,
    store,
    sugestoes as sugerir,
    update,
} from '@/routes/lista';

type Item = {
    id: number;
    produto_id: number;
    produto: string;
    categoria: string;
    unidade: string;
    quantidade: number | null;
    casa: boolean;
    ultimo: {
        data: string;
        local: string | null;
        quantidade: number;
        preco_unitario: number;
    } | null;
    custo_estimado: number | null;
};

type Produto = {
    id: number;
    nome: string;
    unidade: string;
    aliases: string[];
    usos: number;
};

type Sugestao = {
    produto_id: number;
    produto: string;
    unidade: string;
    quantidade: number;
    casa: boolean;
    proxima: string;
    dias_para_proxima: number;
};

const props = defineProps<{
    itens: Item[];
    produtos: Produto[];
    sugestoes: Sugestao[];
}>();

// --- Sugestões ---
const adicionandoSugestao = ref(false);

function adicionarSugestoes(ids: number[]) {
    router.post(
        sugerir().url,
        { produto_ids: ids },
        {
            preserveScroll: true,
            onStart: () => (adicionandoSugestao.value = true),
            onFinish: () => (adicionandoSugestao.value = false),
        },
    );
}

function quando(dias: number): string {
    if (dias < 0) {
        return `atrasada há ${-dias} ${dias === -1 ? 'dia' : 'dias'}`;
    }

    if (dias === 0) {
        return 'hoje';
    }

    return `em ${dias} ${dias === 1 ? 'dia' : 'dias'}`;
}

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Lista de compras', href: index() }],
    },
});

// --- Adicionar ---
const busca = ref('');
const escolhido = ref<Produto | null>(null);
const form = useForm({
    produto_id: null as number | null,
    quantidade: '',
    pessoal: false,
});
const erros = computed(() => form.errors as Record<string, string>);

function escolher(p: Produto) {
    escolhido.value = p;
    form.produto_id = p.id;
}

// Mudou o texto depois de escolher: o produto deixa de valer.
watch(busca, (texto) => {
    if (escolhido.value && texto !== escolhido.value.nome) {
        escolhido.value = null;
        form.produto_id = null;
    }
});

function adicionar() {
    form.transform((d) => ({
        ...d,
        quantidade: lerNumero(d.quantidade),
    })).post(store().url, {
        preserveScroll: true,
        onSuccess: () => {
            busca.value = '';
            escolhido.value = null;
            form.reset('produto_id', 'quantidade');
        },
    });
}

// --- Lista ---
const filtro = ref<'tudo' | 'casa' | 'meus'>('tudo');

const visiveis = computed(() =>
    props.itens.filter(
        (i) => filtro.value === 'tudo' || (filtro.value === 'casa') === i.casa,
    ),
);

const grupos = computed(() => {
    const mapa = new Map<string, Item[]>();

    for (const i of visiveis.value) {
        mapa.set(i.categoria, [...(mapa.get(i.categoria) ?? []), i]);
    }

    return [...mapa].map(([categoria, itens]) => ({
        categoria,
        itens,
        total: itens.reduce((s, i) => s + (i.custo_estimado ?? 0), 0),
    }));
});

const total = computed(() =>
    visiveis.value.reduce((s, i) => s + (i.custo_estimado ?? 0), 0),
);
const semPreco = computed(
    () => visiveis.value.filter((i) => i.custo_estimado === null).length,
);

function mudarQuantidade(item: Item, texto: string) {
    const quantidade = lerNumero(texto);

    if (
        quantidade === item.quantidade ||
        (quantidade !== null && quantidade <= 0)
    ) {
        return;
    }

    router.put(update(item.id).url, { quantidade }, { preserveScroll: true });
}

function remover(item: Item) {
    router.delete(destroy(item.id).url, { preserveScroll: true });
}
</script>

<template>
    <Head title="Lista de compras" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:max-w-3xl">
        <Heading
            title="Lista de compras"
            description="Lista da casa (os dois veem) e seus itens pessoais (só você vê)"
        />

        <form
            class="grid gap-4 rounded-xl border p-4 sm:grid-cols-[1fr_8rem]"
            @submit.prevent="adicionar"
        >
            <div class="grid gap-2">
                <Label for="produto">Produto</Label>
                <Autocompletar
                    id="produto"
                    v-model="busca"
                    :opcoes="produtos"
                    :extras="(p) => p.aliases"
                    :peso="(p) => p.usos"
                    placeholder="Buscar produto…"
                    @escolher="escolher"
                />
                <InputError :message="erros.produto_id" />
            </div>
            <div class="grid gap-2">
                <Label for="quantidade">
                    Quantidade
                    <span v-if="escolhido" class="text-muted-foreground">
                        ({{ escolhido.unidade }})
                    </span>
                </Label>
                <Input
                    id="quantidade"
                    v-model="form.quantidade"
                    inputmode="decimal"
                    placeholder="opcional"
                />
                <InputError :message="erros.quantidade" />
            </div>
            <div class="flex flex-wrap items-center gap-2 sm:col-span-2">
                <div class="flex rounded-md border p-0.5 text-sm">
                    <button
                        type="button"
                        class="rounded px-3 py-1"
                        :class="
                            !form.pessoal
                                ? 'bg-primary text-primary-foreground'
                                : ''
                        "
                        @click="form.pessoal = false"
                    >
                        Casa
                    </button>
                    <button
                        type="button"
                        class="rounded px-3 py-1"
                        :class="
                            form.pessoal
                                ? 'bg-primary text-primary-foreground'
                                : ''
                        "
                        @click="form.pessoal = true"
                    >
                        Meu
                    </button>
                </div>
                <Button
                    type="submit"
                    class="ml-auto"
                    :disabled="form.processing || !form.produto_id"
                >
                    Adicionar
                </Button>
            </div>
        </form>

        <section
            v-if="sugestoes.length"
            class="overflow-hidden rounded-xl border"
        >
            <header
                class="flex flex-wrap items-center gap-2 bg-muted/50 px-4 py-2"
            >
                <div class="flex-1">
                    <div class="text-sm font-medium">
                        Sugestões pelo ritmo de consumo
                    </div>
                    <div class="text-xs text-muted-foreground">
                        Compra prevista para os próximos 7 dias ou atrasada
                    </div>
                </div>
                <Button
                    size="sm"
                    :disabled="adicionandoSugestao"
                    @click="
                        adicionarSugestoes(sugestoes.map((s) => s.produto_id))
                    "
                >
                    Adicionar todas ({{ sugestoes.length }})
                </Button>
            </header>
            <ul class="divide-y">
                <li
                    v-for="s in sugestoes"
                    :key="s.produto_id"
                    class="flex items-center gap-3 px-4 py-2"
                >
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <span class="font-medium">{{ s.produto }}</span>
                            <Badge v-if="!s.casa" variant="secondary"
                                >Meu</Badge
                            >
                        </div>
                        <div
                            class="text-xs"
                            :class="
                                s.dias_para_proxima < 0
                                    ? 'text-amber-700 dark:text-amber-400'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{ quando(s.dias_para_proxima) }}
                        </div>
                    </div>
                    <span class="text-sm whitespace-nowrap tabular-nums"
                        >{{ numero(s.quantidade) }} {{ s.unidade }}</span
                    >
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="adicionandoSugestao"
                        @click="adicionarSugestoes([s.produto_id])"
                    >
                        Adicionar
                    </Button>
                </li>
            </ul>
        </section>

        <div class="flex flex-wrap items-center gap-3">
            <div class="flex rounded-md border p-0.5 text-sm">
                <button
                    v-for="[valor, rotulo] in [
                        ['tudo', 'Tudo'],
                        ['casa', 'Casa'],
                        ['meus', 'Meus'],
                    ] as const"
                    :key="valor"
                    type="button"
                    class="rounded px-3 py-1"
                    :class="
                        filtro === valor
                            ? 'bg-primary text-primary-foreground'
                            : ''
                    "
                    @click="filtro = valor"
                >
                    {{ rotulo }}
                </button>
            </div>
            <Button v-if="itens.length" variant="outline" size="sm" as-child>
                <a :href="pdf().url" target="_blank" rel="noopener">
                    <FileDown class="size-4" />
                    Gerar PDF
                </a>
            </Button>
            <div class="ml-auto text-right">
                <div class="text-sm text-muted-foreground">
                    {{ visiveis.length }}
                    {{ visiveis.length === 1 ? 'item' : 'itens' }} · custo
                    estimado
                </div>
                <div class="text-lg font-semibold tabular-nums">
                    {{ moeda(total) }}
                </div>
                <div v-if="semPreco" class="text-xs text-muted-foreground">
                    {{ semPreco }} sem preço anterior
                </div>
            </div>
        </div>

        <div
            v-if="visiveis.length === 0"
            class="rounded-xl border px-4 py-8 text-center text-sm text-muted-foreground"
        >
            Nenhum item na lista.
        </div>

        <section
            v-for="g in grupos"
            :key="g.categoria"
            class="overflow-hidden rounded-xl border"
        >
            <header
                class="flex items-center justify-between bg-muted/50 px-4 py-2 text-sm font-medium"
            >
                <span>{{ g.categoria }}</span>
                <span class="text-muted-foreground tabular-nums">{{
                    moeda(g.total)
                }}</span>
            </header>
            <ul class="divide-y">
                <li
                    v-for="i in g.itens"
                    :key="i.id"
                    class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2"
                >
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <span class="font-medium">{{ i.produto }}</span>
                            <Badge v-if="!i.casa" variant="secondary"
                                >Meu</Badge
                            >
                        </div>
                        <div class="text-xs text-muted-foreground">
                            <template v-if="i.ultimo">
                                Último: {{ moeda(i.ultimo.preco_unitario) }}/{{
                                    i.unidade
                                }}
                                em {{ data(i.ultimo.data)
                                }}<template v-if="i.ultimo.local">
                                    · {{ i.ultimo.local }}</template
                                >
                            </template>
                            <template v-else>Sem compra anterior</template>
                        </div>
                    </div>
                    <div class="flex items-center gap-1">
                        <Input
                            :model-value="paraCampo(i.quantidade)"
                            class="h-8 w-20 text-right"
                            inputmode="decimal"
                            :placeholder="
                                i.ultimo ? numero(i.ultimo.quantidade) : '—'
                            "
                            :aria-label="`Quantidade de ${i.produto}`"
                            @change="
                                mudarQuantidade(
                                    i,
                                    ($event.target as HTMLInputElement).value,
                                )
                            "
                        />
                        <span class="w-8 text-xs text-muted-foreground">{{
                            i.unidade
                        }}</span>
                    </div>
                    <span class="w-24 text-right tabular-nums">{{
                        i.custo_estimado !== null
                            ? moeda(i.custo_estimado)
                            : '—'
                    }}</span>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="`Remover ${i.produto}`"
                        @click="remover(i)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </li>
            </ul>
        </section>
    </div>
</template>
