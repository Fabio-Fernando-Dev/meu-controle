<?php

use App\Http\Controllers\AnaliseController;
use App\Http\Controllers\AssinaturaController;
use App\Http\Controllers\Auth\TrocarSenhaController;
use App\Http\Controllers\CompraController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EnvioController;
use App\Http\Controllers\ListaComprasController;
use App\Http\Controllers\PendenciaController;
use App\Http\Controllers\ReembolsoController;
use App\Http\Controllers\TransferenciaController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('trocar-senha', [TrocarSenhaController::class, 'edit'])->name('senha.trocar');
    Route::put('trocar-senha', [TrocarSenhaController::class, 'update'])->name('senha.atualizar');

    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('analises', AnaliseController::class)->name('analises');

    Route::resource('compras', CompraController::class)->parameters(['compras' => 'compra']);
    Route::resource('envios', EnvioController::class)->only(['index', 'create', 'store', 'destroy']);
    Route::resource('transferencias', TransferenciaController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('pendencias', [PendenciaController::class, 'index'])->name('pendencias.index');
    Route::post('pendencias/{pendencia}/resolver', [PendenciaController::class, 'resolver'])->name('pendencias.resolver');
    Route::post('pendencias/{pendencia}/reabrir', [PendenciaController::class, 'reabrir'])->name('pendencias.reabrir');
    Route::resource('reembolsos', ReembolsoController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::resource('assinaturas', AssinaturaController::class)->only(['index', 'store', 'update']);
    Route::post('assinaturas/{assinatura}/alternar', [AssinaturaController::class, 'alternar'])->name('assinaturas.alternar');
    Route::get('lista/pdf', [ListaComprasController::class, 'pdf'])->name('lista.pdf');
    Route::post('lista/sugestoes', [ListaComprasController::class, 'sugestoes'])->name('lista.sugestoes');
    Route::resource('lista', ListaComprasController::class)->only(['index', 'store', 'update', 'destroy'])
        ->parameters(['lista' => 'item']);
});

require __DIR__.'/settings.php';
