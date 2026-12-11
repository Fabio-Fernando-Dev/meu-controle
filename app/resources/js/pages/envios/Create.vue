<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Camera, FileAudio, Image as ImageIcon } from '@lucide/vue';
import { computed, onBeforeUnmount, ref } from 'vue';
import CampoSelect from '@/components/CampoSelect.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { usePessoas } from '@/composables/usePessoas';
import { create, index, store } from '@/routes/envios';

const props = defineProps<{
    /** Tamanho máximo em KB. */
    limites: { foto: number; audio: number };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Envios', href: index() },
            { title: 'Enviar nota', href: create() },
        ],
    },
});

const { pessoas, eu } = usePessoas();

const form = useForm({
    tipo: 'foto' as 'foto' | 'audio',
    arquivo: null as File | null,
    pago_por_id: eu.value?.id as number,
    divisao_padrao: 'repartido',
});

const aviso = ref<string | null>(null);
const previa = ref<string | null>(null);

const opcoesDivisao = computed(() => [
    { valor: 'repartido', rotulo: 'Repartido' },
    ...pessoas.value.map((p) => ({ valor: String(p.id), rotulo: p.name })),
]);

function trocarTipo(tipo: 'foto' | 'audio') {
    form.tipo = tipo;
    escolher(null);
}

function escolher(arquivo: File | null) {
    aviso.value = null;
    form.clearErrors('arquivo');

    if (previa.value) {
        URL.revokeObjectURL(previa.value);
        previa.value = null;
    }

    if (arquivo && arquivo.size > props.limites[form.tipo] * 1024) {
        aviso.value = `Arquivo grande demais (máximo ${props.limites[form.tipo] / 1024} MB).`;
        arquivo = null;
    }

    form.arquivo = arquivo;

    if (arquivo && form.tipo === 'foto') {
        previa.value = URL.createObjectURL(arquivo);
    }
}

function aoEscolher(e: Event) {
    const input = e.target as HTMLInputElement;
    escolher(input.files?.[0] ?? null);
    input.value = '';
}

onBeforeUnmount(() => previa.value && URL.revokeObjectURL(previa.value));

function enviar() {
    form.post(store().url, { forceFormData: true });
}

function tamanho(bytes: number): string {
    return bytes >= 1024 * 1024
        ? `${(bytes / 1024 / 1024).toFixed(1).replace('.', ',')} MB`
        : `${Math.ceil(bytes / 1024)} KB`;
}
</script>

<template>
    <Head title="Enviar nota" />

    <form
        class="flex flex-1 flex-col gap-5 p-4 lg:max-w-xl"
        @submit.prevent="enviar"
    >
        <h1 class="text-xl font-semibold">Enviar nota</h1>

        <div class="grid grid-cols-2 gap-1 rounded-lg bg-muted p-1 text-sm">
            <button
                type="button"
                :class="[
                    'rounded-md px-3 py-2',
                    form.tipo === 'foto'
                        ? 'bg-background shadow-sm'
                        : 'text-muted-foreground',
                ]"
                @click="trocarTipo('foto')"
            >
                Foto da nota
            </button>
            <button
                type="button"
                :class="[
                    'rounded-md px-3 py-2',
                    form.tipo === 'audio'
                        ? 'bg-background shadow-sm'
                        : 'text-muted-foreground',
                ]"
                @click="trocarTipo('audio')"
            >
                Arquivo de áudio
            </button>
        </div>

        <div v-if="form.tipo === 'foto'" class="grid gap-3">
            <div class="grid grid-cols-2 gap-2">
                <Button type="button" variant="outline" class="h-16" as-child>
                    <label class="cursor-pointer">
                        <Camera class="size-5" />
                        Tirar foto
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            capture="environment"
                            class="sr-only"
                            @change="aoEscolher"
                        />
                    </label>
                </Button>
                <Button type="button" variant="outline" class="h-16" as-child>
                    <label class="cursor-pointer">
                        <ImageIcon class="size-5" />
                        Da galeria
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            class="sr-only"
                            @change="aoEscolher"
                        />
                    </label>
                </Button>
            </div>
            <p class="text-xs text-muted-foreground">
                Enquadre a nota inteira, com o QR code visível. JPG, PNG ou
                WEBP, até {{ limites.foto / 1024 }} MB.
            </p>
            <img
                v-if="previa"
                :src="previa"
                alt="Prévia da foto"
                class="max-h-96 w-full rounded-lg border object-contain"
            />
        </div>

        <div v-else class="grid gap-3">
            <Button type="button" variant="outline" class="h-16" as-child>
                <label class="cursor-pointer">
                    <FileAudio class="size-5" />
                    Escolher áudio
                    <input
                        type="file"
                        accept="audio/*,.ogg,.opus,.oga,.mp3,.m4a,.wav"
                        class="sr-only"
                        @change="aoEscolher"
                    />
                </label>
            </Button>
            <p class="text-xs text-muted-foreground">
                Ex.: áudio do WhatsApp dizendo local, data, produtos,
                quantidades e preços. OGG/OPUS, MP3, M4A ou WAV, até
                {{ limites.audio / 1024 }} MB.
            </p>
        </div>

        <p
            v-if="form.arquivo"
            class="rounded-lg border bg-muted/50 px-3 py-2 text-sm"
        >
            {{ form.arquivo.name }} · {{ tamanho(form.arquivo.size) }}
        </p>
        <InputError :message="aviso ?? form.errors.arquivo" />

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="pago_por">Quem pagou</Label>
                <CampoSelect id="pago_por" v-model="form.pago_por_id">
                    <option v-for="p in pessoas" :key="p.id" :value="p.id">
                        {{ p.name }}
                    </option>
                </CampoSelect>
                <InputError :message="form.errors.pago_por_id" />
            </div>
            <div class="grid gap-2">
                <Label for="divisao_padrao">Divisão padrão</Label>
                <CampoSelect id="divisao_padrao" v-model="form.divisao_padrao">
                    <option
                        v-for="o in opcoesDivisao"
                        :key="o.valor"
                        :value="o.valor"
                    >
                        {{ o.rotulo }}
                    </option>
                </CampoSelect>
                <InputError :message="form.errors.divisao_padrao" />
            </div>
        </div>

        <div class="flex items-center gap-3">
            <Button type="submit" :disabled="!form.arquivo || form.processing">
                {{ form.processing ? 'Enviando…' : 'Enviar' }}
            </Button>
            <span
                v-if="form.progress"
                class="text-sm text-muted-foreground tabular-nums"
            >
                {{ form.progress.percentage }}%
            </span>
        </div>
        <p class="text-xs text-muted-foreground">
            A leitura acontece em segundo plano. Depois é só revisar e confirmar
            a compra na tela Envios. O arquivo é apagado após a leitura.
        </p>
    </form>
</template>
