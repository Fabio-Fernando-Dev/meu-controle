<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Badge } from '@/components/ui/badge';
import { data, moeda } from '@/lib/formato';
import { show } from '@/routes/compras';
import type { ResumoCompra } from '@/types';

defineProps<{ compras: ResumoCompra[] }>();
</script>

<template>
    <ul class="divide-y rounded-xl border">
        <li v-for="c in compras" :key="c.id">
            <Link
                :href="show(c.id)"
                class="flex items-center gap-3 px-4 py-3 hover:bg-muted/50"
            >
                <div class="w-20 shrink-0 text-sm text-muted-foreground">
                    {{ data(c.data) }}
                </div>
                <div class="min-w-0 flex-1">
                    <div class="truncate font-medium">
                        {{ c.local ?? 'Sem local' }}
                    </div>
                    <div
                        class="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground"
                    >
                        <span>pago por {{ c.pago_por }}</span>
                        <span
                            >· {{ c.itens }}
                            {{ c.itens === 1 ? 'item' : 'itens' }}</span
                        >
                        <Badge v-if="c.parcelas_total" variant="outline"
                            >{{ c.parcelas_total }}x</Badge
                        >
                        <Badge v-if="c.pessoal" variant="secondary"
                            >pessoal</Badge
                        >
                    </div>
                </div>
                <div class="text-right">
                    <div class="font-medium tabular-nums">
                        {{ moeda(c.total) }}
                    </div>
                    <div
                        v-if="!c.pessoal"
                        class="text-xs text-muted-foreground tabular-nums"
                    >
                        sua parte {{ moeda(c.minha_parte) }}
                    </div>
                </div>
            </Link>
        </li>
        <li
            v-if="compras.length === 0"
            class="px-4 py-8 text-center text-sm text-muted-foreground"
        >
            Nenhuma compra encontrada.
        </li>
    </ul>
</template>
