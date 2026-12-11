<script setup lang="ts" generic="T extends { id: number; nome: string }">
import { computed, ref } from 'vue';
import { Input } from '@/components/ui/input';
import { normalizar } from '@/lib/formato';

const props = withDefaults(
    defineProps<{
        opcoes: T[];
        /** Texto extra pesquisável por opção (ex.: nomes alternativos). */
        extras?: (o: T) => string[];
        /** Peso para ordenar (ex.: quantas vezes foi usado). */
        peso?: (o: T) => number;
        placeholder?: string;
        id?: string;
        /** Mostra "Criar …" quando nada bate exatamente. */
        permitirNovo?: boolean;
        limite?: number;
    }>(),
    { limite: 8, permitirNovo: false },
);

const emit = defineEmits<{
    escolher: [opcao: T];
    novo: [texto: string];
}>();

const texto = defineModel<string>({ default: '' });
const aberto = ref(false);
const destaque = ref(0);

const resultados = computed(() => {
    const termos = normalizar(texto.value).split(/\s+/).filter(Boolean);

    if (termos.length === 0) {
        return [];
    }

    const achados: { o: T; nota: number }[] = [];

    for (const o of props.opcoes) {
        const nome = normalizar(o.nome);
        const alvo = [nome, ...(props.extras?.(o) ?? []).map(normalizar)].join(
            ' | ',
        );

        if (!termos.every((t) => alvo.includes(t))) {
            continue;
        }

        let nota = props.peso?.(o) ?? 0;

        if (nome === termos.join(' ')) {
            nota += 1e6;
        } else if (nome.startsWith(termos[0])) {
            nota += 1e4;
        }

        achados.push({ o, nota });
    }

    return achados
        .sort((a, b) => b.nota - a.nota || a.o.nome.localeCompare(b.o.nome))
        .slice(0, props.limite)
        .map((a) => a.o);
});

const mostrarNovo = computed(
    () =>
        props.permitirNovo &&
        texto.value.trim() !== '' &&
        !resultados.value.some(
            (o) => normalizar(o.nome) === normalizar(texto.value.trim()),
        ),
);

const total = computed(
    () => resultados.value.length + (mostrarNovo.value ? 1 : 0),
);

function escolher(i: number) {
    if (i < resultados.value.length) {
        const o = resultados.value[i];
        texto.value = o.nome;
        emit('escolher', o);
    } else if (mostrarNovo.value) {
        emit('novo', texto.value.trim());
    }

    aberto.value = false;
}

function teclado(e: KeyboardEvent) {
    if (!aberto.value && ['ArrowDown', 'ArrowUp'].includes(e.key)) {
        aberto.value = true;

        return;
    }

    if (e.key === 'ArrowDown') {
        destaque.value = (destaque.value + 1) % Math.max(total.value, 1);
        e.preventDefault();
    } else if (e.key === 'ArrowUp') {
        destaque.value =
            (destaque.value - 1 + total.value) % Math.max(total.value, 1);
        e.preventDefault();
    } else if (e.key === 'Enter' && aberto.value && total.value > 0) {
        escolher(destaque.value);
        e.preventDefault();
    } else if (e.key === 'Escape') {
        aberto.value = false;
    }
}

function digitou() {
    aberto.value = true;
    destaque.value = 0;
}
</script>

<template>
    <div class="relative">
        <Input
            :id="id"
            v-model="texto"
            :placeholder="placeholder"
            autocomplete="off"
            @input="digitou"
            @focus="aberto = true"
            @blur="aberto = false"
            @keydown="teclado"
        />
        <ul
            v-if="aberto && total > 0"
            class="absolute z-50 mt-1 max-h-72 w-full overflow-auto rounded-md border bg-popover p-1 text-sm shadow-md"
        >
            <li
                v-for="(o, i) in resultados"
                :key="o.id"
                :class="[
                    'cursor-pointer rounded px-2 py-1.5',
                    i === destaque ? 'bg-accent text-accent-foreground' : '',
                ]"
                @mousedown.prevent="escolher(i)"
                @mouseenter="destaque = i"
            >
                <slot name="opcao" :opcao="o">{{ o.nome }}</slot>
            </li>
            <li
                v-if="mostrarNovo"
                :class="[
                    'cursor-pointer rounded px-2 py-1.5 text-primary',
                    destaque === resultados.length
                        ? 'bg-accent text-accent-foreground'
                        : '',
                ]"
                @mousedown.prevent="escolher(resultados.length)"
                @mouseenter="destaque = resultados.length"
            >
                + Criar “{{ texto.trim() }}”
            </li>
        </ul>
    </div>
</template>
