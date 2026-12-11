<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Troca obrigatória de uma senha provisória no primeiro acesso. */
class TrocarSenhaController extends Controller
{
    public function edit(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->deve_trocar_senha) {
            return to_route('dashboard');
        }

        return Inertia::render('auth/TrocarSenha', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'string', Password::defaults(), 'confirmed', 'different:current_password'],
            'current_password' => ['required', 'string', 'current_password'],
        ]);

        $request->user()->update(['password' => $request->password, 'deve_trocar_senha' => false]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Senha definida.']);

        return to_route('dashboard');
    }
}
