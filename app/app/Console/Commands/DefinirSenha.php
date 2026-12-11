<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class DefinirSenha extends Command
{
    protected $signature = 'senha:definir
        {usuario : login do usuário}
        {--provisoria : A pessoa terá de trocar a senha no próximo login}';

    protected $description = 'Define a senha de um usuário (digitada sem aparecer na tela)';

    public function handle(): int
    {
        $user = User::where('usuario', mb_strtolower($this->argument('usuario')))->first();
        if ($user === null) {
            $this->error('Usuário não encontrado. Use: '.User::pluck('usuario')->implode(', '));

            return self::FAILURE;
        }

        $senha = (string) $this->secret("Nova senha para {$user->name}");
        $confirmacao = (string) $this->secret('Repita a senha');

        $validacao = Validator::make(
            ['password' => $senha, 'password_confirmation' => $confirmacao],
            ['password' => ['required', Password::defaults(), 'confirmed']],
            ['password.confirmed' => 'As senhas não conferem.', 'password.required' => 'A senha não pode ficar vazia.'],
        );
        if ($validacao->fails()) {
            foreach ($validacao->errors()->all() as $erro) {
                $this->error($erro);
            }

            return self::FAILURE;
        }

        $user->update(['password' => $senha, 'deve_trocar_senha' => (bool) $this->option('provisoria')]);

        $this->info($this->option('provisoria')
            ? "Senha provisória definida. {$user->name} vai trocá-la no próximo login."
            : "Senha de {$user->name} definida.");

        return self::SUCCESS;
    }
}
