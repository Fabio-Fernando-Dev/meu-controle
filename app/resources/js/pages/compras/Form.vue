<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import Autocompletar from '@/components/Autocompletar.vue';
import CampoSelect from '@/components/CampoSelect.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePessoas } from '@/composables/usePessoas';
import { data, lerNumero, moeda, numero, paraCampo } from '@/lib/formato';
import { index, show, store, update } from '@/routes/compras';
import { index as envios } from '@/routes/envios';
import { index as pendencias } from '@/routes/pendencias';
import type { Categoria, LocalOpcao, ProdutoOpcao } from '@/types';

type CompraEdicao = {
    id: number | null;
    data: string;
    local_id: number | null;
    local_nome: string;
    pago_por_id: number;
    divisao_padrao: string;
    parcelas_total: number | null;
    valor_total_parcelado: number | null;
    desconto: number;
    observacao: string | null;
    itens: {
        id: number | null;
        produto_id: number | null;
        produto_texto?: string;
        novo_produto?: ItemForm['novo_produto'];
        /** Texto do item como veio da nota ou do áudio. */
        descricao_original?: string | null;
        /** Produto achado por semelhança, não por nome idêntico. */
        sugerido?: boolean;
        quant_embalagem: number;
        num_embalagens: number;
        preco_embalagem: number;
        divisao: string;
        observacao: string | null;
    }[];
};

const props = defineProps<{
    compra: CompraEdicao | null;
    /** Nova compra já preenchida (ex.: vinda de uma pendência). */
    inicial: CompraEdicao | null;
    pendencia: { id: number; mensagem: string } | null;
    /** Nova compra vinda de uma foto ou áudio enviado. */
    envio: {
        id: number;
        tipo: string;
        fonte: string | null;
        avisos: string[];
        transcricao: string | null;
    } | null;
    produtos: ProdutoOpcao[];
    locais: LocalOpcao[];
    categorias: Categoria[];
    unidades: string[];
    hoje: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Compras', href: index() }],
    },
});

const { pessoas, eu, rotuloDivisao } = usePessoas();
const produtoPorId = new Map(props.produtos.map((p) => [p.id, p]));
const categoriaPorId = new Map(props.categorias.map((c) => [c.id, c.nome]));

type ItemForm = {
    chave: number;
    id: number | null;
    produto_id: number | null;
    produto_texto: string;
    novo_produto: {
        nome: string;
        categoria_id: number | null;
        unidade: string;
    } | null;
    descricao_original: string | null;
    sugerido: boolean;
    quant_embalagem: string;
    num_embalagens: string;
    preco_embalagem: string;
    divisao: string;
    segue_padrao: boolean;
    observacao: string;
};

let proximaChave = 1;

function itemVazio(divisao: string): ItemForm {
    return {
        chave: proximaChave++,
        id: null,
        produto_id: null,
        produto_texto: '',
        novo_produto: null,
        descricao_original: null,
        sugerido: false,
        quant_embalagem: '1',
        num_embalagens: '1',
        preco_embalagem: '',
        divisao,
        segue_padrao: true,
        observacao: '',
    };
}

const c = props.compra;
const base = props.compra ?? props.inicial;
const form = useForm({
    dia: base?.data ?? props.hoje,
    local_id: base?.local_id ?? (null as number | null),
    local_nome: base?.local_nome ?? '',
    pago_por_id: base?.pago_por_id ?? (eu.value?.id as number),
    divisao_padrao: base?.divisao_padrao ?? 'repartido',
    parcelado: !!base?.parcelas_total,
    parcelas_total: base?.parcelas_total ? String(base.parcelas_total) : '',
    valor_total_parcelado: paraCampo(base?.valor_total_parcelado),
    desconto: base?.desconto ? paraCampo(base.desconto) : '',
    observacao: base?.observacao ?? '',
    itens: base
        ? base.itens.map<ItemForm>((i) => ({
              chave: proximaChave++,
              id: i.id,
              produto_id: i.produto_id,
              produto_texto:
                  (i.produto_id
                      ? produtoPorId.get(i.produto_id)?.nome
                      : null) ??
                  i.produto_texto ??
                  '',
              novo_produto: i.novo_produto ?? null,
              descricao_original: i.descricao_original ?? null,
              sugerido: i.sugerido ?? false,
              quant_embalagem: paraCampo(i.quant_embalagem),
              num_embalagens: paraCampo(i.num_embalagens),
              preco_embalagem: paraCampo(i.preco_embalagem),
              divisao: i.divisao,
              segue_padrao: i.divisao === base.divisao_padrao,
              observacao: i.observacao ?? '',
          }))
        : [itemVazio('repartido')],
});
const erros = computed(() => form.errors as Record<string, string>);

const etapa = ref<'edicao' | 'revisao'>('edicao');
const avisos = ref<string[]>([]);

const opcoesDivisao = computed(() => [
    { valor: 'repartido', rotulo: 'Repartido (50/50)' },
    ...pessoas.value.map((p) => ({
        valor: String(p.id),
        rotulo: `Só ${p.name}`,
    })),
]);

// Itens que seguem a divisão padrão acompanham a mudança.
watch(
    () => form.divisao_padrao,
    (nova) => {
        for (const i of form.itens) {
            if (i.segue_padrao) {
                i.divisao = nova;
            }
        }
    },
);

function mudouDivisao(i: ItemForm) {
    i.segue_padrao = i.divisao === form.divisao_padrao;
}

// ---- Local
function escolherLocal(l: LocalOpcao) {
    form.local_id = l.id;
    form.local_nome = l.nome;
}

watch(
    () => form.local_nome,
    (texto) => {
        const atual = props.locais.find((l) => l.id === form.local_id);

        if (!atual || atual.nome !== texto) {
            form.local_id = null;
        }
    },
);

// ---- Produtos
function escolherProduto(i: ItemForm, p: ProdutoOpcao) {
    i.produto_id = p.id;
    i.novo_produto = null;
    i.sugerido = false;

    if (p.ultimo && lerNumero(i.preco_embalagem) === null) {
        i.quant_embalagem = paraCampo(p.ultimo.quant_embalagem);
        i.preco_embalagem = paraCampo(p.ultimo.preco_embalagem);
    }

    focarPreco(i);
}

function novoProduto(i: ItemForm, nome: string) {
    i.produto_id = null;
    i.sugerido = false;
    i.novo_produto = { nome, categoria_id: null, unidade: 'unid' };
}

function mudouTextoProduto(i: ItemForm) {
    const p = i.produto_id ? produtoPorId.get(i.produto_id) : null;

    if (p && p.nome !== i.produto_texto) {
        i.produto_id = null;
        i.sugerido = false;
    }

    if (i.novo_produto && i.novo_produto.nome !== i.produto_texto) {
        i.novo_produto = null;
    }
}

function unidade(i: ItemForm): string {
    return i.produto_id
        ? (produtoPorId.get(i.produto_id)?.unidade ?? '')
        : (i.novo_produto?.unidade ?? '');
}

function focarPreco(i: ItemForm) {
    void nextTick(() => document.getElementById(`preco-${i.chave}`)?.focus());
}

function adicionarItem() {
    const novo = itemVazio(form.divisao_padrao);
    form.itens.push(novo);
    void nextTick(() =>
        document.getElementById(`produto-${novo.chave}`)?.focus(),
    );
}

function removerItem(k: number) {
    form.itens.splice(k, 1);

    if (form.itens.length === 0) {
        form.itens.push(itemVazio(form.divisao_padrao));
    }
}

// ---- Contas (mesma regra do CompraService::ratear)
const conta = computed(() => {
    const linhas = form.itens.map((i) => {
        const q = lerNumero(i.quant_embalagem) ?? 0;
        const n = lerNumero(i.num_embalagens) ?? 0;
        const preco = lerNumero(i.preco_embalagem) ?? 0;

        return {
            total: Math.round(preco * n * 100) / 100,
            unitario: q > 0 ? preco / q : null,
        };
    });
    const soma = linhas.reduce((s, l) => s + l.total, 0);
    const desconto = lerNumero(form.desconto) ?? 0;
    const parcelado = form.parcelado
        ? lerNumero(form.valor_total_parcelado)
        : null;
    const juros = parcelado !== null ? parcelado - (soma - desconto) : 0;
    const base = soma - desconto;

    const itens = linhas.map((l) => {
        const d = soma > 0 ? (desconto * l.total) / soma : 0;
        const j = base > 0 ? (juros * (l.total - d)) / base : 0;

        return { ...l, desconto: d, juros: j, efetivo: l.total - d + j };
    });

    const partes = pessoas.value.map((p) => ({
        pessoa: p,
        valor: form.itens.reduce((s, item, k) => {
            const v = itens[k].efetivo;

            if (item.divisao === 'repartido' || item.divisao === 'congelada') {
                return s + v / 2;
            }

            return s + (Number(item.divisao) === p.id ? v : 0);
        }, 0),
    }));

    return {
        itens,
        soma,
        desconto,
        juros,
        total: soma - desconto + juros,
        partes,
    };
});

const devedor = computed(() =>
    conta.value.partes.find(
        (p) => p.pessoa.id !== form.pago_por_id && p.valor > 0.004,
    ),
);

const pessoal = computed(() =>
    form.itens.every((i) => i.divisao === String(form.pago_por_id)),
);

const parcelaAprox = computed(() => {
    const n = lerNumero(form.parcelas_total);
    const t = lerNumero(form.valor_total_parcelado);

    return n && t ? t / n : null;
});

// ---- Revisão e envio
function revisar() {
    const problemas: string[] = [];

    if (!form.dia) {
        problemas.push('Informe a data.');
    } else if (form.dia > props.hoje) {
        problemas.push('A data não pode ser futura.');
    }

    form.itens.forEach((i, k) => {
        const n = k + 1;

        if (!i.produto_id && !i.novo_produto) {
            problemas.push(
                i.produto_texto.trim()
                    ? `Item ${n}: escolha um produto da lista ou clique em “Criar”.`
                    : `Item ${n}: informe o produto.`,
            );
        }

        if (i.novo_produto && !i.novo_produto.categoria_id) {
            problemas.push(`Item ${n}: escolha a categoria do produto novo.`);
        }

        if (lerNumero(i.preco_embalagem) === null) {
            problemas.push(`Item ${n}: informe o preço.`);
        }

        if (
            !(lerNumero(i.quant_embalagem)! > 0) ||
            !(lerNumero(i.num_embalagens)! > 0)
        ) {
            problemas.push(`Item ${n}: quantidade inválida.`);
        }
    });

    if (form.parcelado) {
        const n = lerNumero(form.parcelas_total);

        if (!n || n < 2) {
            problemas.push('Parcelamento: informe 2 ou mais parcelas.');
        }

        if (lerNumero(form.valor_total_parcelado) === null) {
            problemas.push('Parcelamento: informe o total parcelado.');
        }
    }

    if (pessoal.value && form.pago_por_id !== eu.value?.id) {
        problemas.push(
            'Gasto pessoal de outra pessoa: só ela pode lançar. Mude a divisão ou quem pagou.',
        );
    }

    avisos.value = problemas;

    if (problemas.length === 0) {
        etapa.value = 'revisao';
        window.scrollTo({ top: 0 });
    }
}

function confirmar() {
    const envio = form.transform((d) => ({
        data: d.dia,
        local_id: d.local_id,
        local_nome: d.local_nome.trim() || null,
        pago_por_id: d.pago_por_id,
        divisao_padrao: d.divisao_padrao,
        parcelas_total: d.parcelado ? lerNumero(d.parcelas_total) : null,
        valor_total_parcelado: d.parcelado
            ? lerNumero(d.valor_total_parcelado)
            : null,
        desconto: lerNumero(d.desconto) ?? 0,
        observacao: d.observacao || null,
        pendencia_id: props.pendencia?.id ?? null,
        envio_id: props.envio?.id ?? null,
        itens: d.itens.map((i) => ({
            id: i.id,
            produto_id: i.produto_id,
            novo_produto: i.produto_id ? null : i.novo_produto,
            descricao_original: i.descricao_original,
            quant_embalagem: lerNumero(i.quant_embalagem),
            num_embalagens: lerNumero(i.num_embalagens),
            preco_embalagem: lerNumero(i.preco_embalagem),
            divisao: i.divisao,
            observacao: i.observacao || null,
        })),
    }));

    const opcoes = {
        onError: () => {
            etapa.value = 'edicao';
            avisos.value = ['Corrija os campos marcados.'];
        },
    };

    if (c?.id) {
        envio.put(update(c.id).url, opcoes);
    } else {
        envio.post(store().url, opcoes);
    }
}

function erroItem(k: number, campo: string): string | undefined {
    return (form.errors as Record<string, string>)[`itens.${k}.${campo}`];
}

function nomeProduto(i: ItemForm): string {
    return i.produto_id
        ? (produtoPorId.get(i.produto_id)?.nome ?? '')
        : (i.novo_produto?.nome ?? '');
}
</script>

<template>
    <Head :title="c ? 'Editar compra' : 'Nova compra'" />

    <div class="flex flex-1 flex-col gap-4 p-4 lg:max-w-4xl">
        <div class="flex items-center justify-between">
            <h1 class="text-xl font-semibold">
                {{ c ? 'Editar compra' : 'Nova compra' }}
                <span v-if="etapa === 'revisao'" class="text-muted-foreground"
                    >· revisão</span
                >
            </h1>
            <Button v-if="c?.id" variant="ghost" size="sm" as-child>
                <Link :href="show(c.id)">Cancelar</Link>
            </Button>
            <Button v-else-if="pendencia" variant="ghost" size="sm" as-child>
                <Link :href="pendencias()">Voltar às pendências</Link>
            </Button>
            <Button v-else-if="envio" variant="ghost" size="sm" as-child>
                <Link :href="envios()">Voltar aos envios</Link>
            </Button>
        </div>

        <div v-if="envio" class="rounded-lg border bg-muted/50 p-3 text-sm">
            <span class="font-medium">{{
                envio.tipo === 'assinatura'
                    ? 'Lançamento mensal da assinatura.'
                    : envio.fonte === 'sefaz'
                      ? 'Lido da nota na SEFAZ-PR.'
                      : envio.fonte === 'claude' && envio.tipo === 'foto'
                        ? 'Lido da foto pelo Claude.'
                        : envio.tipo === 'audio'
                          ? 'Lido do áudio.'
                          : 'Lido da foto.'
            }}</span>
            Confira local, data, produtos e valores antes de salvar.
            <ul
                v-if="envio.avisos.length"
                class="mt-2 list-disc pl-5 text-amber-700 dark:text-amber-400"
            >
                <li v-for="(aviso, i) in envio.avisos" :key="i">{{ aviso }}</li>
            </ul>
            <details v-if="envio.transcricao" class="mt-2">
                <summary class="cursor-pointer text-muted-foreground">
                    Transcrição do áudio
                </summary>
                <p class="mt-1 whitespace-pre-line italic">
                    “{{ envio.transcricao }}”
                </p>
            </details>
            <InputError
                :message="(form.errors as Record<string, string>).envio_id"
            />
        </div>

        <div v-if="pendencia" class="rounded-lg border bg-muted/50 p-3 text-sm">
            <span class="font-medium">Pendência:</span> {{ pendencia.mensagem }}
            <span class="block text-xs text-muted-foreground">
                Confira os dados abaixo. Ao salvar, a pendência é marcada como
                resolvida.
            </span>
        </div>

        <div
            v-if="avisos.length"
            class="rounded-lg border border-destructive/50 bg-destructive/5 p-3 text-sm text-destructive"
        >
            <p v-for="(a, k) in avisos" :key="k">{{ a }}</p>
        </div>

        <!-- ============ EDIÇÃO ============ -->
        <template v-if="etapa === 'edicao'">
            <section class="grid gap-4 rounded-xl border p-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="data">Data</Label>
                    <Input
                        id="data"
                        v-model="form.dia"
                        type="date"
                        :max="hoje"
                    />
                    <InputError :message="erros.data" />
                </div>
                <div class="grid gap-2">
                    <Label for="pago_por">Quem pagou</Label>
                    <CampoSelect id="pago_por" v-model="form.pago_por_id">
                        <option v-for="p in pessoas" :key="p.id" :value="p.id">
                            {{ p.name }}
                        </option>
                    </CampoSelect>
                    <InputError :message="form.errors.pago_por_id" />
                </div>
                <div class="grid gap-2">
                    <Label for="local">Local</Label>
                    <Autocompletar
                        id="local"
                        v-model="form.local_nome"
                        :opcoes="locais"
                        :peso="(l) => l.usos"
                        placeholder="Mercado, loja, pessoa…"
                        @escolher="escolherLocal"
                    />
                    <p
                        v-if="form.local_nome && !form.local_id"
                        class="text-xs text-muted-foreground"
                    >
                        Local novo: será cadastrado ao salvar.
                    </p>
                    <InputError :message="form.errors.local_nome" />
                </div>
                <div class="grid gap-2">
                    <Label for="divisao_padrao">Divisão padrão dos itens</Label>
                    <CampoSelect
                        id="divisao_padrao"
                        v-model="form.divisao_padrao"
                    >
                        <option
                            v-for="o in opcoesDivisao"
                            :key="o.valor"
                            :value="o.valor"
                        >
                            {{ o.rotulo }}
                        </option>
                    </CampoSelect>
                </div>
            </section>

            <section class="flex flex-col gap-3">
                <h2 class="font-medium">Itens</h2>

                <div
                    v-for="(i, k) in form.itens"
                    :key="i.chave"
                    class="grid gap-3 rounded-xl border p-3 sm:grid-cols-12"
                >
                    <div class="grid gap-1 sm:col-span-5">
                        <Label :for="`produto-${i.chave}`" class="text-xs"
                            >Produto {{ k + 1 }}</Label
                        >
                        <Autocompletar
                            :id="`produto-${i.chave}`"
                            v-model="i.produto_texto"
                            :opcoes="produtos"
                            :extras="(p) => p.aliases"
                            :peso="(p) => p.usos"
                            permitir-novo
                            placeholder="Buscar produto"
                            @escolher="(p) => escolherProduto(i, p)"
                            @novo="(nome) => novoProduto(i, nome)"
                            @update:model-value="mudouTextoProduto(i)"
                        >
                            <template #opcao="{ opcao }">
                                <div class="flex justify-between gap-2">
                                    <span>{{ opcao.nome }}</span>
                                    <span
                                        class="shrink-0 text-xs text-muted-foreground"
                                    >
                                        <template v-if="opcao.ultimo">
                                            {{
                                                moeda(
                                                    opcao.ultimo
                                                        .preco_embalagem,
                                                )
                                            }}
                                            ·
                                        </template>
                                        {{
                                            categoriaPorId.get(
                                                opcao.categoria_id,
                                            )
                                        }}
                                    </span>
                                </div>
                            </template>
                        </Autocompletar>
                        <p
                            v-if="i.descricao_original"
                            class="flex flex-wrap items-center gap-1 text-xs text-muted-foreground"
                        >
                            Na nota: {{ i.descricao_original }}
                            <Badge
                                v-if="i.sugerido && i.produto_id"
                                variant="outline"
                                class="border-amber-500 text-amber-700 dark:text-amber-400"
                                >sugestão: confira</Badge
                            >
                        </p>
                        <InputError :message="erroItem(k, 'produto_id')" />
                    </div>

                    <div class="grid grid-cols-3 gap-2 sm:col-span-6">
                        <div class="grid gap-1">
                            <Label :for="`quant-${i.chave}`" class="text-xs">
                                Qtd/emb.
                                <span class="text-muted-foreground">{{
                                    unidade(i)
                                }}</span>
                            </Label>
                            <Input
                                :id="`quant-${i.chave}`"
                                v-model="i.quant_embalagem"
                                inputmode="decimal"
                            />
                        </div>
                        <div class="grid gap-1">
                            <Label :for="`num-${i.chave}`" class="text-xs"
                                >Nº emb.</Label
                            >
                            <Input
                                :id="`num-${i.chave}`"
                                v-model="i.num_embalagens"
                                inputmode="decimal"
                            />
                        </div>
                        <div class="grid gap-1">
                            <Label :for="`preco-${i.chave}`" class="text-xs"
                                >Preço/emb.</Label
                            >
                            <Input
                                :id="`preco-${i.chave}`"
                                v-model="i.preco_embalagem"
                                inputmode="decimal"
                                placeholder="0,00"
                                @keydown.enter.prevent="adicionarItem"
                            />
                        </div>
                        <InputError
                            class="col-span-3"
                            :message="
                                erroItem(k, 'preco_embalagem') ??
                                erroItem(k, 'quant_embalagem') ??
                                erroItem(k, 'num_embalagens')
                            "
                        />
                    </div>

                    <div class="flex items-end justify-end sm:col-span-1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label="Remover item"
                            @click="removerItem(k)"
                        >
                            <Trash2 class="size-4" />
                        </Button>
                    </div>

                    <div
                        v-if="i.novo_produto"
                        class="grid gap-2 rounded-lg bg-muted/50 p-2 sm:col-span-12 sm:grid-cols-3"
                    >
                        <p class="text-xs text-muted-foreground sm:col-span-3">
                            Produto novo: “{{ i.novo_produto.nome }}”. Use o
                            nome sem marca.
                        </p>
                        <div class="grid gap-1 sm:col-span-2">
                            <Label class="text-xs">Categoria</Label>
                            <CampoSelect v-model="i.novo_produto.categoria_id">
                                <option :value="null" disabled>Escolha…</option>
                                <option
                                    v-for="cat in categorias"
                                    :key="cat.id"
                                    :value="cat.id"
                                >
                                    {{ cat.nome }}
                                </option>
                            </CampoSelect>
                            <InputError
                                :message="
                                    erroItem(k, 'novo_produto.categoria_id')
                                "
                            />
                        </div>
                        <div class="grid gap-1">
                            <Label class="text-xs">Unidade</Label>
                            <CampoSelect v-model="i.novo_produto.unidade">
                                <option
                                    v-for="u in unidades"
                                    :key="u"
                                    :value="u"
                                >
                                    {{ u }}
                                </option>
                            </CampoSelect>
                        </div>
                    </div>

                    <div
                        class="grid grid-cols-2 gap-2 sm:col-span-12 sm:grid-cols-12 sm:items-end"
                    >
                        <div class="grid gap-1 sm:col-span-4">
                            <Label class="text-xs">Divisão</Label>
                            <CampoSelect
                                v-model="i.divisao"
                                @change="mudouDivisao(i)"
                            >
                                <option
                                    v-if="i.divisao === 'congelada'"
                                    value="congelada"
                                >
                                    Ponderado (importado)
                                </option>
                                <option
                                    v-for="o in opcoesDivisao"
                                    :key="o.valor"
                                    :value="o.valor"
                                >
                                    {{ o.rotulo }}
                                </option>
                            </CampoSelect>
                        </div>
                        <div class="grid gap-1 sm:col-span-5">
                            <Label class="text-xs">Observação</Label>
                            <Input v-model="i.observacao" />
                        </div>
                        <div
                            class="col-span-2 text-right text-sm sm:col-span-3"
                        >
                            <span class="font-medium tabular-nums">{{
                                moeda(conta.itens[k].total)
                            }}</span>
                            <span
                                v-if="
                                    conta.itens[k].unitario !== null &&
                                    lerNumero(i.quant_embalagem) !== 1
                                "
                                class="block text-xs text-muted-foreground tabular-nums"
                            >
                                {{ moeda(conta.itens[k].unitario) }}/{{
                                    unidade(i) || 'unid'
                                }}
                            </span>
                        </div>
                    </div>
                </div>

                <Button
                    type="button"
                    variant="outline"
                    class="self-start"
                    @click="adicionarItem"
                >
                    <Plus class="size-4" /> Adicionar item
                </Button>
                <InputError :message="form.errors.itens" />
            </section>

            <section class="grid gap-4 rounded-xl border p-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="desconto">Desconto no total da nota (R$)</Label>
                    <Input
                        id="desconto"
                        v-model="form.desconto"
                        inputmode="decimal"
                        placeholder="0,00"
                    />
                    <p class="text-xs text-muted-foreground">
                        Rateado entre os itens pelo valor de cada um.
                    </p>
                    <InputError :message="form.errors.desconto" />
                </div>
                <div class="grid content-start gap-2">
                    <Label class="flex items-center gap-2">
                        <Checkbox v-model="form.parcelado" />
                        Compra parcelada
                    </Label>
                    <div v-if="form.parcelado" class="grid grid-cols-2 gap-2">
                        <div class="grid gap-1">
                            <Label for="parcelas" class="text-xs"
                                >Nº de parcelas</Label
                            >
                            <Input
                                id="parcelas"
                                v-model="form.parcelas_total"
                                inputmode="numeric"
                            />
                            <InputError :message="form.errors.parcelas_total" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="total_parcelado" class="text-xs"
                                >Total parcelado (R$)</Label
                            >
                            <Input
                                id="total_parcelado"
                                v-model="form.valor_total_parcelado"
                                inputmode="decimal"
                            />
                            <InputError
                                :message="form.errors.valor_total_parcelado"
                            />
                        </div>
                        <p
                            v-if="parcelaAprox"
                            class="col-span-2 text-xs text-muted-foreground"
                        >
                            {{ form.parcelas_total }} ×
                            {{ moeda(parcelaAprox) }} · juros
                            {{ moeda(conta.juros) }}
                        </p>
                    </div>
                </div>
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="obs">Observação da compra</Label>
                    <Input id="obs" v-model="form.observacao" />
                </div>
            </section>

            <div
                class="sticky bottom-0 -mx-4 flex items-center justify-between gap-3 border-t bg-background/95 px-4 py-3 backdrop-blur"
            >
                <div class="text-sm">
                    <div class="font-semibold tabular-nums">
                        {{ moeda(conta.total) }}
                    </div>
                    <div class="text-xs text-muted-foreground">
                        {{ form.itens.length }}
                        {{ form.itens.length === 1 ? 'item' : 'itens' }}
                    </div>
                </div>
                <Button size="lg" @click="revisar">Revisar</Button>
            </div>
        </template>

        <!-- ============ REVISÃO ============ -->
        <template v-else>
            <section class="rounded-xl border p-4 text-sm">
                <div class="flex flex-wrap gap-x-6 gap-y-1">
                    <span
                        ><span class="text-muted-foreground">Data:</span>
                        {{ data(form.dia) }}</span
                    >
                    <span
                        ><span class="text-muted-foreground">Local:</span>
                        {{ form.local_nome || '—' }}
                        <Badge
                            v-if="form.local_nome && !form.local_id"
                            variant="outline"
                            >novo</Badge
                        >
                    </span>
                    <span
                        ><span class="text-muted-foreground">Pago por:</span>
                        {{
                            pessoas.find((p) => p.id === form.pago_por_id)?.name
                        }}</span
                    >
                </div>
                <p v-if="pessoal" class="mt-2 text-muted-foreground">
                    Gasto pessoal: só você verá esta compra, e ela não entra no
                    saldo.
                </p>
            </section>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead
                        class="bg-muted/50 text-left text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-3 py-2">Produto</th>
                            <th class="px-3 py-2 text-right">Quantidade</th>
                            <th class="px-3 py-2 text-right">Total</th>
                            <th class="px-3 py-2">Divisão</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="(i, k) in form.itens" :key="i.chave">
                            <td class="px-3 py-2">
                                {{ nomeProduto(i) }}
                                <Badge v-if="i.novo_produto" variant="outline"
                                    >novo</Badge
                                >
                            </td>
                            <td
                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                {{ numero(lerNumero(i.quant_embalagem)) }}
                                {{ unidade(i) }}
                                <template
                                    v-if="lerNumero(i.num_embalagens) !== 1"
                                    >×
                                    {{
                                        numero(lerNumero(i.num_embalagens))
                                    }}</template
                                >
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ moeda(conta.itens[k].total) }}
                                <div
                                    v-if="
                                        Math.abs(
                                            conta.itens[k].efetivo -
                                                conta.itens[k].total,
                                        ) >= 0.005
                                    "
                                    class="text-xs text-muted-foreground"
                                >
                                    efetivo {{ moeda(conta.itens[k].efetivo) }}
                                </div>
                            </td>
                            <td class="px-3 py-2">
                                {{ rotuloDivisao(i.divisao) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <dl
                class="grid grid-cols-2 gap-y-1 rounded-xl border p-4 text-sm sm:max-w-md"
            >
                <dt class="text-muted-foreground">Itens</dt>
                <dd class="text-right tabular-nums">{{ moeda(conta.soma) }}</dd>
                <template v-if="conta.desconto">
                    <dt class="text-muted-foreground">Desconto</dt>
                    <dd class="text-right tabular-nums">
                        −{{ moeda(conta.desconto) }}
                    </dd>
                </template>
                <template v-if="form.parcelado">
                    <dt class="text-muted-foreground">
                        Juros ({{ form.parcelas_total }}x)
                    </dt>
                    <dd class="text-right tabular-nums">
                        {{ moeda(conta.juros) }}
                    </dd>
                </template>
                <dt class="font-medium">Total</dt>
                <dd class="text-right font-medium tabular-nums">
                    {{ moeda(conta.total) }}
                </dd>
                <template v-for="p in conta.partes" :key="p.pessoa.id">
                    <dt class="text-muted-foreground">
                        Parte de {{ p.pessoa.name }}
                    </dt>
                    <dd class="text-right tabular-nums">
                        {{ moeda(p.valor) }}
                    </dd>
                </template>
            </dl>

            <p v-if="devedor && !pessoal" class="text-sm">
                Por esta compra, {{ devedor.pessoa.name }} fica devendo
                <strong>{{ moeda(devedor.valor) }}</strong> a
                {{ pessoas.find((p) => p.id === form.pago_por_id)?.name
                }}<template v-if="form.parcelado"
                    >, conforme as parcelas forem vencendo</template
                >.
            </p>

            <div class="flex gap-2">
                <Button variant="outline" @click="etapa = 'edicao'"
                    >Voltar e editar</Button
                >
                <Button :disabled="form.processing" @click="confirmar"
                    >Confirmar e salvar</Button
                >
            </div>
        </template>
    </div>
</template>
