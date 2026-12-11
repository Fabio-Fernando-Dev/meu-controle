<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <img
        src="/logo.png"
        alt="Meu Controle"
        :class="[
            'object-contain dark:rounded-md dark:bg-white dark:p-0.5',
            className,
        ]"
        v-bind="$attrs"
    />
</template>
