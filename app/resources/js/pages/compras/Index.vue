<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive, watch } from 'vue';
import CampoSelect from '@/components/CampoSelect.vue';
import TabelaCompras from '@/components/compras/TabelaCompras.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { usePessoas } from '@/composables/usePessoas';
import { moeda } from '@/lib/formato';
import { create, index } from '@/routes/compras';
import type { Paginado, ResumoCompra } from '@/types';

const props = defineProps<{
    compras: Paginado<ResumoCompra>;
    total: number;
    filtros: { mes?: string; busca?: string; pago_por?: string; tipo?: string };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Compras', href: index() }],
    },
});

const { pessoas } = usePessoas();

const filtros = reactive({
    mes: props.filtros.mes ?? '',
    busca: props.filtros.busca ?? '',
    pago_por: props.filtros.pago_por ?? '',
    tipo: props.filtros.tipo ?? '',
});

let espera: ReturnType<typeof setTimeout> | undefined;

watch(filtros, () => {
    clearTimeout(espera);
    espera = setTimeout(() => {
        const query = Object.fromEntries(
            Object.entries(filtros).filter(([, v]) => v !== ''),
        );
        router.get(
            index({ query }).url,
            {},
            { preserveState: true, replace: true },
        );
    }, 300);
});

function limpar() {
    Object.assign(filtros, { mes: '', busca: '', pago_por: '', tipo: '' });
}
</script>

<template>
    <Head title="Compras" />

    <div class="flex flex-1 flex-col gap-4 p-4">
        <div class="flex items-center justify-between">
            <h1 class="text-xl font-semibold">Compras</h1>
            <Button as-child>
                <Link :href="create()">Nova compra</Link>
            </Button>
        </div>

        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <Input
                v-model="filtros.busca"
                placeholder="Buscar local ou produto"
                class="lg:col-span-2"
            />
            <Input v-model="filtros.mes" type="month" aria-label="Mês" />
            <CampoSelect v-model="filtros.pago_por" aria-label="Quem pagou">
                <option value="">Qualquer pagador</option>
                <option v-for="p in pessoas" :key="p.id" :value="String(p.id)">
                    Pago por {{ p.name }}
                </option>
            </CampoSelect>
            <CampoSelect v-model="filtros.tipo" aria-label="Tipo">
                <option value="">Casa e pessoais</option>
                <option value="casa">Só da casa</option>
                <option value="pessoal">Só minhas pessoais</option>
            </CampoSelect>
        </div>

        <div
            class="flex items-center justify-between text-sm text-muted-foreground"
        >
            <span>
                {{ compras.total }} compras · total {{ moeda(total) }}
            </span>
            <Button
                v-if="Object.values(filtros).some((v) => v !== '')"
                variant="ghost"
                size="sm"
                @click="limpar"
            >
                Limpar filtros
            </Button>
        </div>

        <TabelaCompras :compras="compras.data" />

        <div
            v-if="compras.last_page > 1"
            class="flex items-center justify-center gap-3 text-sm"
        >
            <Button
                variant="outline"
                size="sm"
                :disabled="!compras.prev_page_url"
                as-child
            >
                <Link :href="compras.prev_page_url ?? ''" preserve-state
                    >Anterior</Link
                >
            </Button>
            <span
                >Página {{ compras.current_page }} de
                {{ compras.last_page }}</span
            >
            <Button
                variant="outline"
                size="sm"
                :disabled="!compras.next_page_url"
                as-child
            >
                <Link :href="compras.next_page_url ?? ''" preserve-state
                    >Próxima</Link
                >
            </Button>
        </div>
    </div>
</template>
