<?php

use App\Http\Controllers\Api\PatrimonioApiController;
use App\Http\Controllers\Api\SegnalazioneApiController;
use App\Http\Controllers\Api\TelegramWebhookController;
use App\Http\Middleware\AutenticaUtenzePa;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — ProntoPA
|--------------------------------------------------------------------------
|
| Endpoint REST per integrazione con il sito web del Comune (portale cittadini).
| Autenticazione: Laravel Sanctum (Bearer token).
|
| POST /api/segnalazioni              → crea segnalazione dal portale cittadini
| GET  /api/segnalazioni/{id}/stato   → legge stato corrente
|
*/

Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::post('/segnalazioni', [SegnalazioneApiController::class, 'store'])
        ->name('api.segnalazioni.store');

    Route::get('/segnalazioni/{id}/stato', [SegnalazioneApiController::class, 'stato'])
        ->name('api.segnalazioni.stato');
});

// Per UtenzePA: segnalazioni aperte su un immobile o un impianto (segreto condiviso, sola lettura).
Route::get('/patrimonio/{tipo}/{id}/segnalazioni-aperte', [PatrimonioApiController::class, 'segnalazioniAperte'])
    ->whereIn('tipo', ['asset', 'plant'])->where('id', '[0-9]{1,9}')
    ->middleware(['throttle:120,1', AutenticaUtenzePa::class])
    ->name('api.patrimonio.segnalazioni-aperte');

Route::post('/telegram/webhook', TelegramWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('api.telegram.webhook');
