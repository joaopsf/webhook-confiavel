<?php

use App\Http\Controllers\PainelController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PainelController::class, 'index'])->name('painel');

Route::prefix('painel')->group(function () {
    Route::get('estado', [PainelController::class, 'estado'])->middleware('throttle:120,1');

    // O painel é público: limita quem fica martelando os botões.
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('assinar', [PainelController::class, 'assinar']);
        Route::post('destino-teste', [PainelController::class, 'salvarDestinoTeste']);
        Route::post('entregas/{entrega}/reenviar', [PainelController::class, 'reenviar']);
    });
});
