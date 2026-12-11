<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TrocarSenhaTest extends TestCase
{
    use RefreshDatabase;

    public function test_senha_provisoria_obriga_a_trocar_antes_de_usar()
    {
        $user = User::factory()->senhaProvisoria()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('senha.trocar'));
        $this->actingAs($user)->get(route('senha.trocar'))->assertOk();
    }

    public function test_troca_a_senha_provisoria_e_libera_o_acesso()
    {
        $user = User::factory()->senhaProvisoria()->create();

        $this->actingAs($user)
            ->put(route('senha.atualizar'), [
                'current_password' => 'password',
                'password' => 'senha-nova-123',
                'password_confirmation' => 'senha-nova-123',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard'));

        $user->refresh();
        $this->assertFalse($user->deve_trocar_senha);
        $this->assertTrue(Hash::check('senha-nova-123', $user->password));
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
    }

    public function test_nova_senha_precisa_ser_diferente_da_provisoria()
    {
        $user = User::factory()->senhaProvisoria()->create();

        $this->actingAs($user)
            ->put(route('senha.atualizar'), [
                'current_password' => 'password',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertSessionHasErrors('password');
    }

    public function test_comando_define_senha_provisoria()
    {
        $user = User::factory()->create(['usuario' => 'ana']);

        $this->artisan('senha:definir', ['usuario' => 'ana', '--provisoria' => true])
            ->expectsQuestion('Nova senha para '.$user->name, 'provisoria-123')
            ->expectsQuestion('Repita a senha', 'provisoria-123')
            ->assertSuccessful();

        $user->refresh();
        $this->assertTrue($user->deve_trocar_senha);
        $this->assertTrue(Hash::check('provisoria-123', $user->password));
    }

    public function test_comando_recusa_senhas_diferentes()
    {
        User::factory()->create(['usuario' => 'bruno']);

        $this->artisan('senha:definir', ['usuario' => 'bruno'])
            ->expectsQuestion('Nova senha para '.User::first()->name, 'uma-senha')
            ->expectsQuestion('Repita a senha', 'outra-senha')
            ->assertFailed();
    }
}
