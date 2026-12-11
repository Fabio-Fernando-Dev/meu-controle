<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';

const props = defineProps<{
    url: string;
    titulo: string;
    descricao?: string;
}>();

const aberto = ref(false);
const excluindo = ref(false);

function excluir() {
    router.delete(props.url, {
        preserveScroll: true,
        onStart: () => (excluindo.value = true),
        onFinish: () => {
            excluindo.value = false;
            aberto.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="aberto">
        <DialogTrigger as-child>
            <slot>
                <Button variant="ghost" size="sm" class="text-destructive">
                    Excluir
                </Button>
            </slot>
        </DialogTrigger>
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ titulo }}</DialogTitle>
                <DialogDescription v-if="descricao">
                    {{ descricao }}
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <DialogClose as-child>
                    <Button variant="secondary">Cancelar</Button>
                </DialogClose>
                <Button
                    variant="destructive"
                    :disabled="excluindo"
                    @click="excluir"
                >
                    Excluir
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
