<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Peppermint\SystemBridge\Modelle\Verbindung;

abstract class Grundlage extends ServiceProvider
{
    public function boot(): void
    {
        // Admin darf alles; sonst nur, was an der Person steht (Kunden-Admin eines Shops).
        Gate::define('verbindungen.verwalten', fn ($user, ?Laden $laden = null): bool => $user->admin ?? false
            ? true
            : $laden !== null && in_array($laden->id, $user->laeden ?? [], true));

        Route::get('/login', fn () => 'Anmeldung')->name('login');
    }

    public static function tabellen(): void
    {
        Schema::create('laeden', function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->string('adresse')->nullable();
        });
    }

    /** Ein API-Endpunkt, der sagt, über welche Verbindung er gerufen wurde. */
    protected function endpunkt(string $pfad, string $weg): void
    {
        Route::post($pfad, fn (Request $r) => response()->json([
            'einheit' => Verbindung::aus($r)->einheit_id,
            'daten' => $r->json()->all(),
        ]))->middleware("verbindung:{$weg}");
    }
}
