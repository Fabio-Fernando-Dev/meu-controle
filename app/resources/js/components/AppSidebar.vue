<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    ChartColumn,
    Camera,
    ClipboardCheck,
    Repeat,
    HandCoins,
    Inbox,
    LayoutGrid,
    ListChecks,
    Plus,
    ShoppingCart,
} from '@lucide/vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { analises, dashboard } from '@/routes';
import { index as assinaturas } from '@/routes/assinaturas';
import { create, index as compras } from '@/routes/compras';
import { create as enviarNota, index as envios } from '@/routes/envios';
import { index as lista } from '@/routes/lista';
import { index as pendencias } from '@/routes/pendencias';
import { index as reembolsos } from '@/routes/reembolsos';
import { index as transferencias } from '@/routes/transferencias';
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    {
        title: 'Painel',
        href: dashboard(),
        icon: LayoutGrid,
    },
    {
        title: 'Nova compra',
        href: create(),
        icon: Plus,
    },
    {
        title: 'Enviar nota',
        href: enviarNota(),
        icon: Camera,
    },
    {
        title: 'Compras',
        href: compras(),
        icon: ShoppingCart,
    },
    {
        title: 'Envios',
        href: envios(),
        icon: Inbox,
    },
    {
        title: 'Lista de compras',
        href: lista(),
        icon: ListChecks,
    },
    {
        title: 'Análises',
        href: analises(),
        icon: ChartColumn,
    },
    {
        title: 'Assinaturas',
        href: assinaturas(),
        icon: Repeat,
    },
    {
        title: 'Transferências',
        href: transferencias(),
        icon: ArrowLeftRight,
    },
    {
        title: 'Reembolsos',
        href: reembolsos(),
        icon: HandCoins,
    },
    {
        title: 'Pendências',
        href: pendencias(),
        icon: ClipboardCheck,
    },
];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
