<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import Compromissos from '@/components/analises/Compromissos.vue';
import type { DadosCompromissos } from '@/components/analises/Compromissos.vue';
import GraficoBarras from '@/components/analises/GraficoBarras.vue';
import GraficoPreco from '@/components/analises/GraficoPreco.vue';
import HistoricoSaldo from '@/components/analises/HistoricoSaldo.vue';
import type { HistoricoSaldo as DadosSaldo } from '@/components/analises/HistoricoSaldo.vue';
import TabelaRitmo from '@/components/analises/TabelaRitmo.vue';
import type { Ritmo } from '@/components/analises/TabelaRitmo.vue';
import type { PontoPreco } from '@/components/analises/GraficoPreco.vue';
import Autocompletar from '@/components/Autocompletar.vue';
import CampoSelect from '@/components/CampoSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { data as formatarData, mesAno, moeda, numero } from '@/lib/formato';
import { analises } from '@/routes';

type Filtro = {
    inicio: string;
    fim: string;
    visao: 'minha_parte' | 'paguei';
    data: 'compra' | 'parcela';
    escopo: 'tudo' | 'casa' | 'pessoal';
};

type Soma = { nome: string; valor: number };

type ProdutoPreco = {
    id: number;
    nome: string;
    unidade: string;
    aliases: string[];
    usos: number;
};

const props = defineProps<{
    filtro: Filtro;
    resumo: { total: number; compras: number; meses: number };
    gastos: {
        meses: { mes: string; casa: number; pessoal: number }[];
        categorias: Soma[];
        locais: Soma[];
        divisoes: Soma[];
        produtos: {
            nome: string;
            unidade: string;
            valor: number;
            percentual: number;
            quantidade: number;
            compras: number;
        }[];
    };
    produtos: ProdutoPreco[];
    compromissos: DadosCompromissos;
    preco: {
        produto: ProdutoPreco;
        pontos: PontoPreco[];
        mercados: {
            local: string;
            medio: number;
            ultimo: number;
            data_ultimo: string;
            compras: number;
        }[];
    } | null;
    ritmo: Ritmo[];
    saldo: DadosSaldo | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Análises', href: analises() }],
    },
});

const filtro = reactive<Filtro & { produto: number | '' }>({
    ...props.filtro,
    produto: props.preco?.produto.id ?? '',
});
const textoProduto = ref(props.preco?.produto.nome ?? '');

/** Casa × pessoal por mês; com um filtro de escopo, só a série que sobra (mantendo a cor). */
const seriesMes = computed(() =>
    [
        {
            nome: 'Casa',
            cor: 0,
            valores: props.gastos.meses.map((m) => m.casa),
            usar: props.filtro.escopo !== 'pessoal',
        },
        {
            nome: 'Pessoal',
            cor: 1,
            valores: props.gastos.meses.map((m) => m.pessoal),
            usar: props.filtro.escopo !== 'casa',
        },
    ].filter((s) => s.usar),
);

const ranking = (somas: Soma[]) => ({
    rotulos: somas.map((s) => s.nome),
    series: [{ nome: 'Valor', valores: somas.map((s) => s.valor) }],
});

const maisPesam = computed(() => {
    const p = props.gastos.produtos;

    return {
        rotulos: p.map((x) => x.nome),
        series: [{ nome: 'Valor', valores: p.map((x) => x.valor) }],
        extras: [
            {
                titulo: '% do total',
                valores: p.map((x) => `${numero(x.percentual)}%`),
            },
            {
                titulo: 'Quantidade',
                valores: p.map((x) => `${numero(x.quantidade)} ${x.unidade}`),
            },
            { titulo: 'Compras', valores: p.map((x) => String(x.compras)) },
        ],
    };
});

let espera: ReturnType<typeof setTimeout> | undefined;

watch(filtro, () => {
    clearTimeout(espera);
    espera = setTimeout(() => {
        const { produto, ...resto } = filtro;
        router.get(
            analises({ query: produto ? { ...resto, produto } : resto }).url,
            {},
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }, 300);
});

/** Atalhos de período, em meses "aaaa-mm". */
function mesesAtras(n: number): string {
    const d = new Date();
    d.setDate(1);
    d.setMonth(d.getMonth() - n);

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

function periodo(inicio: string, fim: string) {
    Object.assign(filtro, { inicio, fim });
}

const atalhos = [
    { rotulo: 'Este mês', inicio: () => mesesAtras(0) },
    { rotulo: '3 meses', inicio: () => mesesAtras(2) },
    { rotulo: '12 meses', inicio: () => mesesAtras(11) },
    { rotulo: 'Este ano', inicio: () => `${new Date().getFullYear()}-01` },
];
</script>

<template>
    <Head title="Análises" />

    <div class="flex flex-1 flex-col gap-4 p-4">
        <h1 class="text-xl font-semibold">Análises</h1>

        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <label class="flex flex-col gap-1 text-sm">
                <span class="text-muted-foreground">De</span>
                <Input v-model="filtro.inicio" type="month" />
            </label>
            <label class="flex flex-col gap-1 text-sm">
                <span class="text-muted-foreground">Até</span>
                <Input v-model="filtro.fim" type="month" />
            </label>
            <label class="flex flex-col gap-1 text-sm">
                <span class="text-muted-foreground">Valores</span>
                <CampoSelect v-model="filtro.visao">
                    <option value="minha_parte">Minha parte</option>
                    <option value="paguei">O que eu paguei</option>
                </CampoSelect>
            </label>
            <label class="flex flex-col gap-1 text-sm">
                <span class="text-muted-foreground">Parceladas</span>
                <CampoSelect v-model="filtro.data">
                    <option value="compra">Pela data da compra</option>
                    <option value="parcela">Pelo mês de cada parcela</option>
                </CampoSelect>
            </label>
            <label class="flex flex-col gap-1 text-sm">
                <span class="text-muted-foreground">Gastos</span>
                <CampoSelect v-model="filtro.escopo">
                    <option value="tudo">Casa e pessoais</option>
                    <option value="casa">Só da casa</option>
                    <option value="pessoal">Só meus pessoais</option>
                </CampoSelect>
            </label>
        </div>

        <div class="flex flex-wrap gap-2">
            <Button
                v-for="a in atalhos"
                :key="a.rotulo"
                variant="outline"
                size="sm"
                @click="periodo(a.inicio(), mesesAtras(0))"
            >
                {{ a.rotulo }}
            </Button>
        </div>

        <div class="rounded-xl border p-4">
            <p class="text-sm text-muted-foreground">
                {{ mesAno(filtro.inicio) }} a {{ mesAno(filtro.fim) }}
            </p>
            <p class="text-2xl font-semibold">{{ moeda(resumo.total) }}</p>
            <p class="text-sm text-muted-foreground">
                {{ resumo.compras }} compras em {{ resumo.meses }}
                {{ resumo.meses === 1 ? 'mês' : 'meses' }}
            </p>
        </div>

        <GraficoBarras
            titulo="Gasto por mês"
            :rotulos="gastos.meses.map((m) => mesAno(m.mes))"
            :series="seriesMes"
            empilhado
        />

        <div class="grid gap-4 lg:grid-cols-2">
            <GraficoBarras
                titulo="Por categoria"
                v-bind="ranking(gastos.categorias)"
                horizontal
            />
            <GraficoBarras
                titulo="Por local"
                v-bind="ranking(gastos.locais)"
                horizontal
            />
            <GraficoBarras
                titulo="Por divisão"
                v-bind="ranking(gastos.divisoes)"
                horizontal
            />
        </div>

        <GraficoBarras
            titulo="Produtos que mais pesam"
            v-bind="maisPesam"
            horizontal
        />

        <section class="flex flex-col gap-3 rounded-xl border p-4">
            <div>
                <h2 class="font-medium">Preço por produto</h2>
                <p class="text-sm text-muted-foreground">
                    Preço por unidade pago à vista (com desconto, sem juros), no
                    período escolhido. Os outros filtros não se aplicam aqui.
                </p>
            </div>

            <Autocompletar
                v-model="textoProduto"
                :opcoes="produtos"
                :extras="(p) => p.aliases"
                :peso="(p) => p.usos"
                placeholder="Buscar produto"
                class="max-w-md"
                @escolher="(p) => (filtro.produto = p.id)"
            />

            <template v-if="preco">
                <p
                    v-if="preco.pontos.length === 0"
                    class="py-8 text-center text-sm text-muted-foreground"
                >
                    Nenhuma compra de {{ preco.produto.nome }} no período.
                </p>
                <template v-else>
                    <GraficoPreco
                        :pontos="preco.pontos"
                        :unidade="preco.produto.unidade"
                    />

                    <div class="overflow-x-auto">
                        <table class="tabela-dados w-full text-sm tabular-nums">
                            <thead class="text-muted-foreground">
                                <tr class="border-b">
                                    <th class="py-1 text-left font-normal">
                                        Local
                                    </th>
                                    <th class="py-1 text-right font-normal">
                                        Preço médio
                                    </th>
                                    <th class="py-1 text-right font-normal">
                                        Último
                                    </th>
                                    <th class="py-1 text-right font-normal">
                                        Em
                                    </th>
                                    <th class="py-1 text-right font-normal">
                                        Compras
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="m in preco.mercados"
                                    :key="m.local"
                                    class="border-b last:border-0"
                                >
                                    <td class="py-1">{{ m.local }}</td>
                                    <td class="py-1 text-right">
                                        {{ moeda(m.medio) }} /
                                        {{ preco.produto.unidade }}
                                    </td>
                                    <td class="py-1 text-right">
                                        {{ moeda(m.ultimo) }}
                                    </td>
                                    <td class="py-1 text-right">
                                        {{ formatarData(m.data_ultimo) }}
                                    </td>
                                    <td class="py-1 text-right">
                                        {{ m.compras }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </template>
        </section>

        <Compromissos
            :compromissos="compromissos"
            :visao="
                props.filtro.visao === 'paguei'
                    ? 'o que eu pago'
                    : 'minha parte'
            "
        />

        <TabelaRitmo :ritmo="ritmo" />

        <HistoricoSaldo v-if="saldo" :saldo="saldo" />
    </div>
</template>
