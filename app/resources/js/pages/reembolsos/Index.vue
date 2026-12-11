<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import CampoSelect from '@/components/CampoSelect.vue';
import ConfirmarExclusao from '@/components/ConfirmarExclusao.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePessoas } from '@/composables/usePessoas';
import { data, lerNumero, moeda, paraCampo } from '@/lib/formato';
import { destroy, index, store, update } from '@/routes/reembolsos';

type Reembolso = {
    id: number;
    data: string;
    de_quem: string;
    recebido_por_id: number;
    dono_id: number | null;
    valor: number;
    observacao: string | null;
};

const props = defineProps<{ reembolsos: Reembolso[]; hoje: string }>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Reembolsos', href: index() }],
    },
});

const { pessoas, eu, nome } = usePessoas();
const editando = ref<number | null>(null);

const vazio = () => ({
    dia: props.hoje,
    de_quem: '',
    recebido_por_id: eu.value?.id as number | null,
    dono_id: null as number | null,
    valor: '',
    observacao: '',
});

const form = useForm(vazio());
const erros = computed(() => form.errors as Record<string, string>);

function editar(r: Reembolso) {
    editando.value = r.id;
    form.defaults({
        dia: r.data,
        de_quem: r.de_quem,
        recebido_por_id: r.recebido_por_id,
        dono_id: r.dono_id,
        valor: paraCampo(r.valor),
        observacao: r.observacao ?? '',
    });
    form.reset();
    form.clearErrors();
}

function cancelar() {
    editando.value = null;
    form.defaults(vazio());
    form.reset();
    form.clearErrors();
}

function salvar() {
    const opcoes = { preserveScroll: true, onSuccess: cancelar };
    const f = form.transform(({ dia, ...d }) => ({
        ...d,
        data: dia,
        valor: lerNumero(d.valor),
    }));

    if (editando.value) {
        f.put(update(editando.value).url, opcoes);
    } else {
        f.post(store().url, opcoes);
    }
}
</script>

<template>
    <Head title="Reembolsos" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:max-w-3xl">
        <Heading
            title="Reembolsos"
            description="Dinheiro devolvido por outras pessoas ou lojas"
        />

        <form
            class="grid gap-4 rounded-xl border p-4 sm:grid-cols-2"
            @submit.prevent="salvar"
        >
            <div class="grid gap-2">
                <Label for="data">Data</Label>
                <Input id="data" v-model="form.dia" type="date" :max="hoje" />
                <InputError :message="erros.data" />
            </div>
            <div class="grid gap-2">
                <Label for="valor">Valor (R$)</Label>
                <Input
                    id="valor"
                    v-model="form.valor"
                    inputmode="decimal"
                    placeholder="0,00"
                />
                <InputError :message="form.errors.valor" />
            </div>
            <div class="grid gap-2">
                <Label for="de_quem">De quem</Label>
                <Input
                    id="de_quem"
                    v-model="form.de_quem"
                    placeholder="Ex.: Mercado Livre, Pai"
                />
                <InputError :message="form.errors.de_quem" />
            </div>
            <div class="grid gap-2">
                <Label for="recebido">Quem recebeu</Label>
                <CampoSelect id="recebido" v-model="form.recebido_por_id">
                    <option v-for="p in pessoas" :key="p.id" :value="p.id">
                        {{ p.name }}
                    </option>
                </CampoSelect>
                <InputError :message="form.errors.recebido_por_id" />
            </div>
            <div class="grid gap-2">
                <Label for="dono">Divisão</Label>
                <CampoSelect id="dono" v-model="form.dono_id">
                    <option :value="null">Repartido</option>
                    <option v-for="p in pessoas" :key="p.id" :value="p.id">
                        {{ p.name }}
                    </option>
                </CampoSelect>
                <InputError :message="form.errors.dono_id" />
            </div>
            <div class="grid gap-2">
                <Label for="obs">Observação</Label>
                <Input id="obs" v-model="form.observacao" />
            </div>
            <div class="flex gap-2 sm:col-span-2">
                <Button type="submit" :disabled="form.processing">
                    {{ editando ? 'Salvar alteração' : 'Registrar' }}
                </Button>
                <Button
                    v-if="editando"
                    type="button"
                    variant="ghost"
                    @click="cancelar"
                >
                    Cancelar
                </Button>
            </div>
        </form>

        <ul class="divide-y rounded-xl border">
            <li
                v-for="r in reembolsos"
                :key="r.id"
                class="flex items-center gap-3 px-4 py-2"
                :class="{ 'bg-muted/50': editando === r.id }"
            >
                <span class="w-20 text-sm text-muted-foreground">{{
                    data(r.data)
                }}</span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate"
                        >{{ r.de_quem }} → {{ nome(r.recebido_por_id) }}</span
                    >
                    <span class="text-xs text-muted-foreground">
                        {{ r.dono_id ? nome(r.dono_id) : 'Repartido' }}
                        <template v-if="r.observacao">
                            · {{ r.observacao }}</template
                        >
                    </span>
                </span>
                <span class="font-medium tabular-nums">{{
                    moeda(r.valor)
                }}</span>
                <Button variant="ghost" size="sm" @click="editar(r)"
                    >Editar</Button
                >
                <ConfirmarExclusao
                    :url="destroy(r.id).url"
                    titulo="Excluir reembolso?"
                    :descricao="`${r.de_quem}, ${moeda(r.valor)} em ${data(r.data)}.`"
                />
            </li>
            <li
                v-if="reembolsos.length === 0"
                class="px-4 py-8 text-center text-sm text-muted-foreground"
            >
                Nenhum reembolso.
            </li>
        </ul>
    </div>
</template>
