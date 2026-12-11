<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Autocompletar from '@/components/Autocompletar.vue';
import CampoSelect from '@/components/CampoSelect.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePessoas } from '@/composables/usePessoas';
import { data, lerNumero, moeda, paraCampo } from '@/lib/formato';
import { alternar, index, store, update } from '@/routes/assinaturas';

type Assinatura = {
    id: number;
    produto_id: number;
    produto: string | null;
    local: string | null;
    pago_por_id: number;
    divisao: string;
    valor: number;
    dia_mes: number;
    inicio: string;
    ultimo_lancamento: string | null;
    ativa: boolean;
};

type ProdutoOpcao = { id: number; nome: string; aliases: string[] };

const props = defineProps<{
    assinaturas: Assinatura[];
    produtos: ProdutoOpcao[];
    locais: string[];
    categorias: { id: number; nome: string }[];
    hoje: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Assinaturas', href: index() }],
    },
});

const { pessoas, eu, nome, rotuloDivisao } = usePessoas();
const editando = ref<number | null>(null);
const categoriaContas =
    props.categorias.find((c) => c.nome.toLowerCase() === 'contas')?.id ?? null;

function vazio() {
    return {
        produto_id: null as number | null,
        produto_texto: '',
        novo_produto: null as {
            nome: string;
            categoria_id: number | null;
        } | null,
        local_nome: '',
        pago_por_id: (eu.value?.id ?? null) as number | null,
        divisao: 'repartido',
        valor: '',
        dia_mes: String(Number(props.hoje.slice(8, 10))),
        inicio: props.hoje,
    };
}

const form = useForm(vazio());
const erros = computed(() => form.errors as Record<string, string>);

function escolherProduto(p: ProdutoOpcao) {
    form.produto_id = p.id;
    form.novo_produto = null;
}

function novoProduto(texto: string) {
    form.produto_id = null;
    form.novo_produto = { nome: texto, categoria_id: categoriaContas };
}

function mudouTexto() {
    const p = props.produtos.find((x) => x.id === form.produto_id);

    if (p && p.nome !== form.produto_texto) {
        form.produto_id = null;
    }

    if (form.novo_produto && form.novo_produto.nome !== form.produto_texto) {
        form.novo_produto = null;
    }
}

function editar(a: Assinatura) {
    editando.value = a.id;
    form.defaults({
        produto_id: a.produto_id,
        produto_texto: a.produto ?? '',
        novo_produto: null,
        local_nome: a.local ?? '',
        pago_por_id: a.pago_por_id,
        divisao: a.divisao,
        valor: paraCampo(a.valor),
        dia_mes: String(a.dia_mes),
        inicio: a.inicio,
    });
    form.reset();
    form.clearErrors();
}

function cancelar() {
    editando.value = null;
    form.defaults(vazio());
    form.reset();
    form.clearErrors();
}

function salvar() {
    const opcoes = { preserveScroll: true, onSuccess: cancelar };
    const f = form.transform(({ produto_texto: _texto, ...d }) => ({
        ...d,
        novo_produto: d.produto_id ? null : d.novo_produto,
        local_nome: d.local_nome || null,
        valor: lerNumero(d.valor),
        dia_mes: Number(d.dia_mes),
    }));

    if (editando.value) {
        f.put(update(editando.value).url, opcoes);
    } else {
        f.post(store().url, opcoes);
    }
}

function alternarAtiva(a: Assinatura) {
    router.post(alternar(a.id).url, {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Assinaturas" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:max-w-3xl">
        <Heading
            title="Assinaturas"
            description="Mensalidades que viram, todo mês no dia da cobrança, um lançamento para você revisar em Envios"
        />

        <form
            class="grid gap-4 rounded-xl border p-4 sm:grid-cols-2"
            @submit.prevent="salvar"
        >
            <div class="grid gap-2 sm:col-span-2">
                <Label for="produto">Produto</Label>
                <Autocompletar
                    id="produto"
                    v-model="form.produto_texto"
                    :opcoes="produtos"
                    :extras="(p) => p.aliases"
                    permitir-novo
                    placeholder="Ex.: Google Drive"
                    @escolher="escolherProduto"
                    @novo="novoProduto"
                    @update:model-value="mudouTexto"
                />
                <InputError
                    :message="erros.produto_id ?? erros['novo_produto.nome']"
                />
            </div>
            <div
                v-if="form.novo_produto"
                class="grid gap-2 rounded-lg bg-muted/50 p-2 sm:col-span-2"
            >
                <p class="text-xs text-muted-foreground">
                    Produto novo: “{{ form.novo_produto.nome }}”.
                </p>
                <Label for="categoria" class="text-xs">Categoria</Label>
                <CampoSelect
                    id="categoria"
                    v-model="form.novo_produto.categoria_id"
                >
                    <option :value="null" disabled>Escolha…</option>
                    <option
                        v-for="cat in categorias"
                        :key="cat.id"
                        :value="cat.id"
                    >
                        {{ cat.nome }}
                    </option>
                </CampoSelect>
                <InputError :message="erros['novo_produto.categoria_id']" />
            </div>
            <div class="grid gap-2">
                <Label for="local">Local</Label>
                <Input id="local" v-model="form.local_nome" list="locais" />
                <datalist id="locais">
                    <option v-for="l in locais" :key="l" :value="l" />
                </datalist>
            </div>
            <div class="grid gap-2">
                <Label for="valor">Valor mensal (R$)</Label>
                <Input
                    id="valor"
                    v-model="form.valor"
                    inputmode="decimal"
                    placeholder="0,00"
                />
                <InputError :message="form.errors.valor" />
            </div>
            <div class="grid gap-2">
                <Label for="pago">Quem paga</Label>
                <CampoSelect id="pago" v-model="form.pago_por_id">
                    <option v-for="p in pessoas" :key="p.id" :value="p.id">
                        {{ p.name }}
                    </option>
                </CampoSelect>
                <InputError :message="form.errors.pago_por_id" />
            </div>
            <div class="grid gap-2">
                <Label for="divisao">Divisão</Label>
                <CampoSelect id="divisao" v-model="form.divisao">
                    <option value="repartido">Repartido</option>
                    <option
                        v-for="p in pessoas"
                        :key="p.id"
                        :value="String(p.id)"
                    >
                        {{ p.name }}
                    </option>
                </CampoSelect>
            </div>
            <div class="grid gap-2">
                <Label for="dia">Dia da cobrança</Label>
                <Input
                    id="dia"
                    v-model="form.dia_mes"
                    type="number"
                    min="1"
                    max="31"
                />
                <InputError :message="form.errors.dia_mes" />
            </div>
            <div class="grid gap-2">
                <Label for="inicio">Início</Label>
                <Input id="inicio" v-model="form.inicio" type="date" />
                <InputError :message="form.errors.inicio" />
            </div>
            <div class="flex gap-2 sm:col-span-2">
                <Button type="submit" :disabled="form.processing">
                    {{ editando ? 'Salvar alteração' : 'Criar assinatura' }}
                </Button>
                <Button
                    v-if="editando"
                    type="button"
                    variant="ghost"
                    @click="cancelar"
                >
                    Cancelar
                </Button>
            </div>
        </form>

        <ul class="divide-y rounded-xl border">
            <li
                v-for="a in assinaturas"
                :key="a.id"
                class="flex flex-wrap items-center gap-3 px-4 py-2"
                :class="{
                    'bg-muted/50': editando === a.id,
                    'text-muted-foreground': !a.ativa,
                }"
            >
                <div class="min-w-0 flex-1">
                    <p>
                        {{ a.produto }}
                        <span
                            v-if="a.local"
                            class="text-xs text-muted-foreground"
                            >· {{ a.local }}</span
                        >
                        <span v-if="!a.ativa" class="text-xs">
                            · encerrada</span
                        >
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Dia {{ a.dia_mes }} · paga {{ nome(a.pago_por_id) }} ·
                        {{ rotuloDivisao(a.divisao) }}
                        <template v-if="a.ultimo_lancamento">
                            · último lançamento {{ data(a.ultimo_lancamento) }}
                        </template>
                    </p>
                </div>
                <span class="font-medium tabular-nums">{{
                    moeda(a.valor)
                }}</span>
                <Button variant="ghost" size="sm" @click="editar(a)"
                    >Editar</Button
                >
                <Button variant="ghost" size="sm" @click="alternarAtiva(a)">
                    {{ a.ativa ? 'Encerrar' : 'Reativar' }}
                </Button>
            </li>
            <li
                v-if="assinaturas.length === 0"
                class="px-4 py-8 text-center text-sm text-muted-foreground"
            >
                Nenhuma assinatura.
            </li>
        </ul>
    </div>
</template>
