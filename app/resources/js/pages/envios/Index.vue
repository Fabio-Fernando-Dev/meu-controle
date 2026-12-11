<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';
import ConfirmarExclusao from '@/components/ConfirmarExclusao.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { data, dataHora, moeda } from '@/lib/formato';
import { create } from '@/routes/compras';
import { create as enviarNota, destroy, index } from '@/routes/envios';

type Envio = {
    id: number;
    tipo: 'foto' | 'audio' | 'assinatura' | string;
    status: 'processando' | 'aguardando_revisao' | 'falhou' | string;
    erro: string | null;
    local: string | null;
    data: string | null;
    itens: number;
    total: number;
    enviado_em: string | null;
};

const props = defineProps<{ envios: Envio[]; fila_parada: boolean }>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Envios', href: index() }],
    },
});

const tipos: Record<string, string> = {
    foto: 'Foto',
    audio: 'Áudio',
    assinatura: 'Assinatura',
};

// Enquanto houver envio processando, atualiza a lista a cada 5 s.
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    timer = setInterval(() => {
        if (props.envios.some((e) => e.status === 'processando')) {
            router.reload({ only: ['envios'] });
        }
    }, 5000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <Head title="Envios" />

    <div class="flex flex-1 flex-col gap-4 p-4 lg:max-w-4xl">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h1 class="text-xl font-semibold">Envios aguardando revisão</h1>
            <Button size="sm" as-child>
                <Link :href="enviarNota()">Enviar nota</Link>
            </Button>
        </div>

        <div
            v-if="fila_parada"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
        >
            Há envio processando há mais de 2 minutos. A fila está rodando? Ela
            precisa estar ligada junto com o sistema (<code
                >php app/artisan queue:work --tries=1</code
            >).
        </div>

        <p
            v-if="envios.length === 0"
            class="rounded-xl border px-4 py-8 text-center text-sm text-muted-foreground"
        >
            Nenhum envio para revisar.
        </p>

        <ul v-else class="divide-y rounded-xl border">
            <li
                v-for="e in envios"
                :key="e.id"
                class="flex flex-wrap items-center justify-between gap-3 p-4"
            >
                <div class="flex min-w-0 flex-col gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge variant="outline">{{
                            tipos[e.tipo] ?? e.tipo
                        }}</Badge>
                        <span class="font-medium">
                            {{ e.local ?? 'Local não identificado' }}
                        </span>
                        <span
                            v-if="e.data"
                            class="text-sm text-muted-foreground"
                        >
                            {{ data(e.data) }}
                        </span>
                    </div>
                    <p
                        v-if="e.status === 'aguardando_revisao'"
                        class="text-sm text-muted-foreground"
                    >
                        {{ e.itens }} {{ e.itens === 1 ? 'item' : 'itens' }} ·
                        {{ moeda(e.total) }}
                    </p>
                    <p
                        v-else-if="e.status === 'processando'"
                        class="text-sm text-muted-foreground"
                    >
                        Processando…
                    </p>
                    <p v-else class="text-sm text-destructive">
                        {{ e.erro ?? 'Não foi possível ler.' }}
                    </p>
                    <p
                        v-if="e.enviado_em"
                        class="text-xs text-muted-foreground"
                    >
                        Enviado em {{ dataHora(e.enviado_em) }}
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <Button
                        v-if="e.status === 'aguardando_revisao'"
                        size="sm"
                        as-child
                    >
                        <Link :href="create({ query: { envio: e.id } })"
                            >Revisar</Link
                        >
                    </Button>
                    <ConfirmarExclusao
                        v-if="e.status !== 'processando'"
                        :url="destroy(e.id).url"
                        titulo="Descartar envio?"
                        descricao="O que foi lido será apagado. Nenhuma compra é criada."
                    />
                </div>
            </li>
        </ul>
    </div>
</template>
