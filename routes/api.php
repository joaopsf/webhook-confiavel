<?php

use App\Http\Controllers\EntradaController;
use Illuminate\Support\Facades\Route;

// Sem sessão e sem CSRF: quem chama é outro sistema, e quem prova a origem é o HMAC.
Route::post('entrada/{fonte}', EntradaController::class)
    ->where('fonte', '[a-z0-9_-]{1,40}')
    ->middleware('throttle:120,1');
