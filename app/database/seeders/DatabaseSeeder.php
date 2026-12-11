<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Cria as duas contas do sistema. A senha inicial é aleatória e
     * desconhecida: defina com `php artisan senha:definir <usuario>`.
     */
    public function run(): void
    {
        foreach (['fabio' => 'Fabio', 'joice' => 'Joice'] as $usuario => $nome) {
            User::firstOrCreate(['usuario' => $usuario], [
                'name' => $nome,
                'email' => "{$usuario}@meucontrole.local",
                'password' => Str::random(40),
                'deve_trocar_senha' => true,
                'email_verified_at' => now(),
            ]);
        }
    }
}
