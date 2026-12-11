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
import { destroy, index, store, update } from '@/routes/transferencias';

type Transferencia = {
    id: number;
    data: string;
    de_id: number;
    para_id: number;
    valor: number;
    observacao: string | null;
};

const props = defineProps<{
    transferencias: Transferencia[];
    sugestao: { de_id?: string; para_id?: string; valor?: string };
    hoje: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Transferências', href: index() }],
    },
});

const { pessoas, nome } = usePessoas();
const editando = ref<number | null>(null);

function vazio() {
    const de = Number(props.sugestao.de_id) || pessoas.value[1]?.id || null;
    const para =
        Number(props.sugestao.para_id) ||
        pessoas.value.find((p) => p.id !== de)?.id ||
        null;

    return {
        dia: props.hoje,
        de_id: de as number | null,
        para_id: para as number | null,
        valor: paraCampo(lerNumero(props.sugestao.valor)),
        observacao: '',
    };
}

const form = useForm(vazio());
const erros = computed(() => form.errors as Record<string, string>);

function editar(t: Transferencia) {
    editando.value = t.id;
    form.defaults({
        dia: t.data,
        de_id: t.de_id,
        para_id: t.para_id,
        valor: paraCampo(t.valor),
        observacao: t.observacao ?? '',
    });
    form.reset();
    form.clearErrors();
}

function cancelar() {
    editando.value = null;
    form.defaults({ ...vazio(), valor: '' });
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
    <Head title="Transferências" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:max-w-3xl">
        <Heading
            title="Transferências"
            description="Dinheiro passado de um para o outro (acertos de saldo)"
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
                <Label for="de">Quem passou</Label>
                <CampoSelect id="de" v-model="form.de_id">
                    <option v-for="p in pessoas" :key="p.id" :value="p.id">
                        {{ p.name }}
                    </option>
                </CampoSelect>
                <InputError :message="form.errors.de_id" />
            </div>
            <div class="grid gap-2">
                <Label for="para">Quem recebeu</Label>
                <CampoSelect id="para" v-model="form.para_id">
                    <option v-for="p in pessoas" :key="p.id" :value="p.id">
                        {{ p.name }}
                    </option>
                </CampoSelect>
                <InputError :message="form.errors.para_id" />
            </div>
            <div class="grid gap-2 sm:col-span-2">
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
                v-for="t in transferencias"
                :key="t.id"
                class="flex items-center gap-3 px-4 py-2"
                :class="{ 'bg-muted/50': editando === t.id }"
            >
                <span class="w-20 text-sm text-muted-foreground">{{
                    data(t.data)
                }}</span>
                <span class="flex-1">
                    {{ nome(t.de_id) }} → {{ nome(t.para_id) }}
                    <span
                        v-if="t.observacao"
                        class="text-xs text-muted-foreground"
                    >
                        · {{ t.observacao }}
                    </span>
                </span>
                <span class="font-medium tabular-nums">{{
                    moeda(t.valor)
                }}</span>
                <Button variant="ghost" size="sm" @click="editar(t)"
                    >Editar</Button
                >
                <ConfirmarExclusao
                    :url="destroy(t.id).url"
                    titulo="Excluir transferência?"
                    :descricao="`${nome(t.de_id)} → ${nome(t.para_id)}, ${moeda(t.valor)} em ${data(t.data)}. O saldo será recalculado.`"
                />
            </li>
            <li
                v-if="transferencias.length === 0"
                class="px-4 py-8 text-center text-sm text-muted-foreground"
            >
                Nenhuma transferência.
            </li>
        </ul>
    </div>
</template>
