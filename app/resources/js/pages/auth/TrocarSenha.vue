<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { atualizar } from '@/routes/senha';

defineOptions({
    layout: {
        title: 'Defina sua senha',
        description:
            'Você entrou com uma senha provisória. Escolha uma senha só sua para continuar.',
    },
});

defineProps<{
    passwordRules: string;
}>();
</script>

<template>
    <Head title="Defina sua senha" />

    <Form
        v-bind="atualizar.form()"
        :reset-on-error="[
            'password',
            'password_confirmation',
            'current_password',
        ]"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
    >
        <div class="grid gap-2">
            <Label for="current_password">Senha provisória</Label>
            <PasswordInput
                id="current_password"
                name="current_password"
                required
                v-focus
                autocomplete="current-password"
            />
            <InputError :message="errors.current_password" />
        </div>

        <div class="grid gap-2">
            <Label for="password">Nova senha</Label>
            <PasswordInput
                id="password"
                name="password"
                required
                autocomplete="new-password"
                :passwordrules="passwordRules"
            />
            <InputError :message="errors.password" />
        </div>

        <div class="grid gap-2">
            <Label for="password_confirmation">Repita a nova senha</Label>
            <PasswordInput
                id="password_confirmation"
                name="password_confirmation"
                required
                autocomplete="new-password"
                :passwordrules="passwordRules"
            />
        </div>

        <Button type="submit" class="w-full" :disabled="processing">
            <Spinner v-if="processing" />
            Salvar e continuar
        </Button>

        <Link
            :href="logout()"
            as="button"
            class="text-center text-sm text-muted-foreground underline underline-offset-4"
        >
            Sair
        </Link>
    </Form>
</template>
