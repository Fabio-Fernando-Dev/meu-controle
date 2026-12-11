<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Quem entrou com senha provisória só pode trocar a senha ou sair. */
class ExigirTrocaDeSenha
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->deve_trocar_senha && ! $request->routeIs('senha.trocar', 'senha.atualizar', 'logout')) {
            return redirect()->route('senha.trocar');
        }

        return $next($request);
    }
}
