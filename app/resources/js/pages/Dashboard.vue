<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import TabelaCompras from '@/components/compras/TabelaCompras.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { moeda } from '@/lib/formato';
import { dashboard } from '@/routes';
import { create, index as compras } from '@/routes/compras';
import { create as enviarNota, index as indexEnvios } from '@/routes/envios';
import { index as indexLista } from '@/routes/lista';
import { index as indexPendencias } from '@/routes/pendencias';
import { index as transferencias } from '@/routes/transferencias';
import type { ResumoCompra } from '@/types';

type PessoaSaldo = { id: number; nome: string };

defineProps<{
    saldo: { valor: number; devedor: PessoaSaldo; credor: PessoaSaldo } | null;
    mes: { casa: number; minha_parte: number; compras: number };
    parcelas_futuras: number;
    pendencias: number;
    envios: { aguardando: number; processando: number; falharam: number };
    ultimas: ResumoCompra[];
    lista: {
        casa: number;
        meus: number;
        custo_estimado: number;
        sugestoes: number;
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Painel', href: dashboard() }],
    },
});
</script>

<template>
    <Head title="Painel" />

    <div class="flex flex-1 flex-col gap-4 p-4">
        <Card v-if="saldo">
            <CardHeader>
                <CardDescription>Saldo entre vocês</CardDescription>
                <CardTitle
                    v-if="saldo.valor >= 0.01"
                    class="text-2xl tabular-nums"
                >
                    {{ saldo.devedor.nome }} deve {{ moeda(saldo.valor) }} a
                    {{ saldo.credor.nome }}
                </CardTitle>
                <CardTitle v-else class="text-2xl">Tudo acertado</CardTitle>
            </CardHeader>
            <CardContent
                v-if="saldo.valor >= 0.01"
                class="flex flex-wrap items-center justify-between gap-3"
            >
                <p class="text-sm text-muted-foreground">
                    Se {{ saldo.devedor.nome }} passar
                    {{ moeda(saldo.valor) }} para {{ saldo.credor.nome }}, fica
                    tudo acertado.
                </p>
                <Button variant="outline" size="sm" as-child>
                    <Link
                        :href="
                            transferencias({
                                query: {
                                    de_id: saldo.devedor.id,
                                    para_id: saldo.credor.id,
                                    valor: saldo.valor,
                                },
                            })
                        "
                    >
                        Registrar acerto
                    </Link>
                </Button>
            </CardContent>
        </Card>

        <Card v-if="envios.aguardando || envios.processando || envios.falharam">
            <CardContent
                class="flex flex-wrap items-center justify-between gap-3"
            >
                <div class="text-sm">
                    <span class="font-medium"
                        >Aguardando revisão: {{ envios.aguardando }}</span
                    >
                    <span
                        v-if="envios.processando"
                        class="text-muted-foreground"
                    >
                        · processando: {{ envios.processando }}</span
                    >
                    <span v-if="envios.falharam" class="text-destructive">
                        · com falha: {{ envios.falharam }}</span
                    >
                </div>
                <Button size="sm" as-child>
                    <Link :href="indexEnvios()">Ver envios</Link>
                </Button>
            </CardContent>
        </Card>

        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <Card>
                <CardHeader>
                    <CardDescription>Casa neste mês</CardDescription>
                    <CardTitle class="tabular-nums">{{
                        moeda(mes.casa)
                    }}</CardTitle>
                </CardHeader>
                <CardContent class="text-xs text-muted-foreground">
                    Sua parte: {{ moeda(mes.minha_parte) }} ·
                    {{ mes.compras }} compras
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription
                        >Parcelas dos próximos meses</CardDescription
                    >
                    <CardTitle class="tabular-nums">{{
                        moeda(parcelas_futuras)
                    }}</CardTitle>
                </CardHeader>
                <CardContent class="text-xs text-muted-foreground">
                    Sua parte nas parcelas que ainda vão vencer
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription>Pendências para revisar</CardDescription>
                    <CardTitle class="tabular-nums">{{ pendencias }}</CardTitle>
                </CardHeader>
                <CardContent
                    class="flex items-center justify-between text-xs text-muted-foreground"
                >
                    Itens que precisam de decisão
                    <Link
                        v-if="pendencias"
                        :href="indexPendencias()"
                        class="text-primary underline underline-offset-4"
                    >
                        Revisar
                    </Link>
                </CardContent>
            </Card>
            <Card>
                <CardHeader>
                    <CardDescription>Lista de compras</CardDescription>
                    <CardTitle class="tabular-nums">
                        {{ lista.casa + lista.meus }}
                        {{ lista.casa + lista.meus === 1 ? 'item' : 'itens' }}
                        <span
                            v-if="lista.custo_estimado"
                            class="text-sm font-normal text-muted-foreground"
                        >
                            · ≈ {{ moeda(lista.custo_estimado) }}
                        </span>
                    </CardTitle>
                </CardHeader>
                <CardContent
                    class="flex items-center justify-between gap-2 text-xs text-muted-foreground"
                >
                    <span>
                        Casa: {{ lista.casa }} · seus: {{ lista.meus }}
                        <template v-if="lista.sugestoes">
                            ·
                            <span class="text-amber-700 dark:text-amber-400">
                                {{ lista.sugestoes }}
                                {{
                                    lista.sugestoes === 1
                                        ? 'sugestão'
                                        : 'sugestões'
                                }}
                            </span>
                        </template>
                    </span>
                    <Link
                        :href="indexLista()"
                        class="text-primary underline underline-offset-4"
                    >
                        Abrir
                    </Link>
                </CardContent>
            </Card>
        </div>

        <div class="flex items-center justify-between">
            <h2 class="text-lg font-semibold">Últimas compras</h2>
            <div class="flex gap-2">
                <Button variant="ghost" size="sm" as-child>
                    <Link :href="compras()">Ver todas</Link>
                </Button>
                <Button variant="outline" size="sm" as-child>
                    <Link :href="enviarNota()">Enviar nota</Link>
                </Button>
                <Button size="sm" as-child>
                    <Link :href="create()">Nova compra</Link>
                </Button>
            </div>
        </div>
        <TabelaCompras :compras="ultimas" />
    </div>
</template>
