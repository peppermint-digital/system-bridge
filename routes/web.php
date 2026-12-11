<?php

use Illuminate\Support\Facades\Route;
use Peppermint\SystemBridge\Http\Controllers\SeiteController;
use Peppermint\SystemBridge\Http\Controllers\ZulassenController;
use Peppermint\SystemBridge\Http\Middleware\DarfVerwalten;

// Die Pfade sind Teil der Absprache zwischen den Produkten und nicht einstellbar.
Route::middleware([...(array) config('system-bridge.web_middleware'), DarfVerwalten::class])
    ->prefix('verbindungen')
    ->name('verbindungen.')
    ->group(function (): void {
        Route::get('/', [SeiteController::class, 'index'])->name('index');
        Route::post('/anfragen', [SeiteController::class, 'verbinden'])->name('verbinden');
        Route::get('/zurueck', [SeiteController::class, 'zurueck'])->name('zurueck');

        Route::get('/zulassen', [ZulassenController::class, 'zeige'])->name('zulassen');
        Route::post('/zulassen', [ZulassenController::class, 'erlaube'])->name('erlauben');
        Route::post('/zulassen/bestaetigen', [ZulassenController::class, 'bestaetigen'])->name('bestaetigen');
        Route::post('/zulassen/ablehnen', [ZulassenController::class, 'lehneAb'])->name('ablehnen');

        Route::post('/{id}/pruefen', [SeiteController::class, 'pruefen'])->whereNumber('id')->name('pruefen');
        Route::post('/{id}/erneuern', [SeiteController::class, 'erneuern'])->whereNumber('id')->name('erneuern');
        Route::post('/{id}/standard', [SeiteController::class, 'standard'])->whereNumber('id')->name('standard');
        Route::post('/{id}/trennen', [SeiteController::class, 'trennen'])->whereNumber('id')->name('trennen');
    });
