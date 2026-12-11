<?php

use Illuminate\Support\Facades\Route;
use Peppermint\SystemBridge\Http\Controllers\ApiController;

// Drosselung vor dem Nachweis, damit auch Fehlversuche zählen.
Route::middleware('throttle:verbindungen')->prefix('api/verbindungen')->name('verbindungen.api.')->group(function (): void {
    Route::get('/anfragen/{kennung}', [ApiController::class, 'anfrage'])->name('anfrage');
    Route::post('/einloesen', [ApiController::class, 'einloesen'])->name('einloesen');

    Route::middleware('verbindung')->group(function (): void {
        Route::get('/stand', [ApiController::class, 'stand'])->name('stand');
        Route::post('/erneuern', [ApiController::class, 'erneuern'])->name('erneuern');
        Route::post('/trennen', [ApiController::class, 'trennen'])->name('trennen');
    });
});
