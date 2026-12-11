import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { Pessoa } from '@/types';

/** As duas pessoas do sistema e quem está logado. */
export function usePessoas() {
    const page = usePage();
    const pessoas = computed<Pessoa[]>(() => page.props.pessoas ?? []);
    const eu = computed(() => page.props.auth.user);

    function nome(id: number | null | undefined): string {
        return pessoas.value.find((p) => p.id === id)?.name ?? '';
    }

    /** 'repartido' | id → rótulo. */
    function rotuloDivisao(divisao: string | number | null): string {
        if (divisao === null || divisao === 'repartido') {
            return 'Repartido';
        }

        if (divisao === 'congelada') {
            return 'Ponderado (importado)';
        }

        return nome(Number(divisao));
    }

    return { pessoas, eu, nome, rotuloDivisao };
}
