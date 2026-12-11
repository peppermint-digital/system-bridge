<?php

use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Peppermint\SystemBridge\Ablauf\Pflege;
use Peppermint\SystemBridge\Ereignisse\VerbindungGetrennt;
use Peppermint\SystemBridge\Ereignisse\VerbindungHergestellt;
use Peppermint\SystemBridge\Facades\Verbindungen;
use Peppermint\SystemBridge\Fehler\MehrdeutigeVerbindung;
use Peppermint\SystemBridge\Geheim;
use Peppermint\SystemBridge\Http\Controllers\SeiteController;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Tests\Welt\Laden;
use Peppermint\SystemBridge\Tests\Welt\ManagerProvider;
use Peppermint\SystemBridge\Tests\Welt\Produkt;

function schluesselVon(Produkt $p): string
{
    return $p->in(fn () => Verbindung::query()->latest('id')->first()->ausgang_schluessel);
}

function rufeManager($test, string $schluessel): int
{
    return $test->shop()->in(fn () => Http::withToken($schluessel)->post('https://manager.test/api/shop/orders'))->status();
}

function melde($test): int
{
    return $test->manager()->in(fn () => Verbindungen::fuer('shop.bestandsmeldung', 2)->client('shop.bestandsmeldung')->post('/api/verwaltung/stock', ['skus' => ['A']]))->status();
}

// ---- Erneuern ----------------------------------------------------------

it('erneuert den Schluessel, und der alte gilt danach nicht mehr', function () {
    $this->verbindeShop();
    $alt = schluesselVon($this->shop());
    $seite = $this->manager()->seite('POST', '/verbindungen/1/erneuern');

    expect($seite['meldung']['art'])->toBe('erfolg')
        ->and(schluesselVon($this->shop()))->not->toBe($alt)
        ->and(rufeManager($this, $alt))->toBe(401)
        ->and($this->bestelle()->status())->toBe(200);
});

it('laesst waehrend des Erneuerns beide Schluessel gelten', function () {
    $this->verbindeShop();
    $alt = schluesselVon($this->shop());
    $gesehen = [];
    $this->welt->dazwischen = function ($r) use (&$gesehen, $alt) {
        if (str_ends_with($r->url(), '/erneuern')) {
            $this->welt->dazwischen = null;
            $gesehen = [rufeManager($this, $alt), rufeManager($this, $r->data()['schluessel'])];
        }

        return null;
    };
    $this->manager()->rufe('POST', '/verbindungen/1/erneuern');

    expect($gesehen)->toBe([200, 200]);
});

it('erneuert auch das Signatur-Geheimnis', function () {
    $this->verbindeShop();
    $alt = $this->manager()->in(fn () => Verbindung::first()->signatur_ausgang);
    $waehrend = null;
    $this->welt->dazwischen = function ($r) use (&$waehrend) {
        if (str_ends_with($r->url(), '/erneuern')) {
            $this->welt->dazwischen = null;
            $waehrend = melde($this);
        }

        return null;
    };
    $this->shop()->rufe('POST', '/verbindungen/1/erneuern');

    expect($waehrend)->toBe(200)
        ->and($this->manager()->in(fn () => Verbindung::first()->signatur_ausgang))->not->toBe($alt)
        ->and(melde($this))->toBe(200)
        ->and($this->shop()->in(fn () => Verbindung::first()->signatur_eingang_neu))->toBeNull();
});

it('sperrt niemanden aus, wenn die Antwort beim Erneuern verloren geht', function () {
    $this->verbindeShop();
    $verliere = function ($r) {
        if (str_ends_with($r->url(), '/erneuern')) {
            $this->welt->dazwischen = null;
            $this->shop()->server($r);
            throw new ConnectionException('weg');
        }

        return null;
    };

    // Zweimal hintereinander, und dazwischen wird weiter bestellt.
    foreach ([1, 2] as $versuch) {
        $this->welt->dazwischen = $verliere;
        expect($this->manager()->seite('POST', '/verbindungen/1/erneuern')['meldung']['art'])->toBe('fehler')
            ->and($this->bestelle()->status())->toBe(200);
    }

    // Verloren, und beim dritten Versuch kommt gar nichts erst an.
    $this->welt->dazwischen = fn ($r) => str_ends_with($r->url(), '/erneuern') ? throw new ConnectionException('weg') : null;
    $this->manager()->rufe('POST', '/verbindungen/1/erneuern');
    $this->welt->dazwischen = null;
    expect($this->bestelle()->status())->toBe(200);

    $this->manager()->seite('POST', '/verbindungen/1/pruefen');
    expect($this->manager()->verbindungen()[0]->eingang_hash_neu)->toBeNull()->and($this->bestelle()->status())->toBe(200);
});

it('nimmt den neuen Schluessel zurueck, wenn die Gegenseite ablehnt', function () {
    $this->verbindeShop();
    $this->welt->dazwischen = fn ($r) => str_ends_with($r->url(), '/erneuern') ? Factory::response(['message' => 'nein'], 409) : null;
    $this->manager()->seite('POST', '/verbindungen/1/erneuern');

    expect($this->manager()->verbindungen()[0]->eingang_hash_neu)->toBeNull()->and($this->bestelle()->status())->toBe(200);
});

it('laesst einen Schluesseldieb weder umleiten noch aussperren', function () {
    $this->verbindeShop();
    $gestohlen = schluesselVon($this->shop());
    $vorher = schluesselVon($this->manager());
    $dieb = $this->sfp()->in(fn () => Http::withToken($gestohlen)->post('https://manager.test/api/verbindungen/erneuern', [
        'schluessel' => Geheim::neu(), 'adresse' => 'https://sfp.test', 'von' => 'https://sfp.test',
    ]));

    expect($dieb->status())->toBe(409)
        ->and(schluesselVon($this->manager()))->toBe($vorher)
        ->and($this->manager()->verbindungen()[0]->gegenstelle_adresse)->toBe('https://shop.test')
        ->and($this->welt->pfadeAn('https://sfp.test'))->toBe([])
        ->and(melde($this))->toBe(200);
});

// ---- Trennen und Zustand -----------------------------------------------

it('trennt auf beiden Seiten', function () {
    $this->verbindeShop();
    $alt = schluesselVon($this->shop());
    $seite = $this->shop()->seite('POST', '/verbindungen/1/trennen');

    expect($seite['meldung']['art'])->toBe('erfolg')
        ->and($this->staende($this->shop()))->toBe(['getrennt'])
        ->and($this->staende($this->manager()))->toBe(['getrennt_von_gegenseite'])
        ->and(rufeManager($this, $alt))->toBe(401)
        ->and($this->shop()->in(fn () => Verbindung::first()->ausgang_schluessel))->toBeNull();
});

it('trennt auch, wenn die Gegenseite gerade nicht erreichbar ist, und sagt es', function () {
    $this->verbindeShop();
    $this->welt->tot['https://manager.test'] = true;
    $seite = $this->shop()->seite('POST', '/verbindungen/1/trennen');
    expect($seite['meldung']['art'])->toBe('hinweis')->and($this->staende($this->shop()))->toBe(['getrennt']);

    // Die Gegenseite merkt es beim nächsten Aufruf.
    expect($this->staende($this->manager()))->toBe(['aktiv'])->and(melde($this))->toBe(401)
        ->and($this->staende($this->manager()))->toBe(['getrennt_von_gegenseite']);
});

it('haelt ein gewoehnliches 401 oder 500 nicht fuer getrennt', function (int $status) {
    $this->verbindeShop();
    $this->welt->dazwischen = fn () => Factory::response(['message' => 'x'], $status);
    $this->bestelle();

    expect($this->staende($this->shop()))->toBe(['aktiv'])
        ->and($this->shop()->verbindungen()[0]->letzter_fehler)->toBe("Antwort {$status}");
})->with([401, 500]);

it('merkt beim Pruefen, dass die Gegenseite getrennt hat', function () {
    $this->verbindeShop();
    $this->manager()->in(fn () => Verbindung::query()->delete());
    $seite = $this->shop()->seite('POST', '/verbindungen/1/pruefen');

    expect($seite['meldung']['art'])->toBe('fehler')->and($this->staende($this->shop()))->toBe(['getrennt_von_gegenseite']);
});

it('haelt fest, wann zuletzt gerufen wurde, und was schiefging', function () {
    $this->verbindeShop();
    Carbon::setTestNow($spaeter = now()->addHour()->startOfSecond());
    $this->bestelle();
    expect($this->shop()->verbindungen()[0]->ausgang_ok_am->equalTo($spaeter))->toBeTrue()
        ->and($this->manager()->verbindungen()[0]->eingang_am->equalTo($spaeter))->toBeTrue();

    $this->welt->tot['https://manager.test'] = true;
    expect(fn () => $this->bestelle())->toThrow(ConnectionException::class);
    expect($this->shop()->verbindungen()[0]->letzter_fehler)->toBe('Nicht erreichbar');

    $this->welt->tot = [];
    $this->bestelle();
    expect($this->shop()->verbindungen()[0]->letzter_fehler)->toBeNull();
});

it('zeigt nach einem Wechsel von APP_KEY „neu verbinden“, statt abzustuerzen', function () {
    $this->verbindeShop();
    $this->shop()->in(function () {
        $neu = new Encrypter(random_bytes(32), 'AES-256-CBC');
        app()->instance('encrypter', $neu);
        Crypt::clearResolvedInstance('encrypter');
    });
    $this->shop()->neuerBrowser();

    expect($this->bestelle())->toBeNull()
        ->and($this->shop()->verbindungen()[0]->getRawOriginal('ausgang_schluessel'))->not->toBeNull();

    $zeilen = $this->shop()->in(fn () => app(SeiteController::class)->index(tap(request(), fn ($r) => $r->setLaravelSession(app('session.store')))));
    $props = (fn () => $this->props)->call($zeilen);
    expect($props['verbindungen'][0]['hinweis'])->toContain('neu verbinden');

    $this->shop()->in(fn () => app(Pflege::class)->trenne(Verbindung::first()));
    expect($this->staende($this->shop()))->toBe(['getrennt']);
});

it('meldet Herstellen und Trennen als Ereignis', function () {
    $gehoert = [];
    foreach (['shop' => $this->shop(), 'manager' => $this->manager()] as $name => $p) {
        $p->in(function () use (&$gehoert, $name) {
            Event::listen(VerbindungHergestellt::class, function () use (&$gehoert, $name) {
                $gehoert[] = "+{$name}";
            });
            Event::listen(VerbindungGetrennt::class, function () use (&$gehoert, $name) {
                $gehoert[] = "-{$name}";
            });
        });
    }
    $this->verbindeShop();
    $this->shop()->rufe('POST', '/verbindungen/1/trennen');

    expect($gehoert)->toBe(['+manager', '+shop', '-shop', '-manager']);
});

it('prueft per Befehl alle Verbindungen', function () {
    $this->verbindeShop();
    expect($this->shop()->in(fn () => Artisan::call('verbindungen:pruefen')))->toBe(0);

    $this->welt->tot['https://manager.test'] = true;
    expect($this->shop()->in(fn () => Artisan::call('verbindungen:pruefen')))->toBe(1);
});

// ---- Mehrere Gegenstellen ----------------------------------------------

it('fragt nach, statt bei mehreren Gegenstellen stumm eine zu nehmen', function () {
    $this->verbindeShop();
    $zweiter = $this->welt->baue('https://manager2.test', ManagerProvider::class);
    $zweiter->in(fn () => Laden::create(['name' => 'Crewtex', 'slug' => 'crewtex']));
    $this->verbinde($this->shop(), $zweiter, 'shop:1', '1');

    // Der erste ist von selbst der Standard geblieben.
    $welche = fn () => $this->shop()->in(fn () => Verbindungen::fuer('shop.bestellungen', 1)->gegenstelle_adresse);
    expect($welche())->toBe('https://manager.test');

    $this->shop()->rufe('POST', '/verbindungen/2/standard', ['weg' => 'shop.bestellungen']);
    expect($welche())->toBe('https://manager2.test');

    $this->shop()->in(fn () => Verbindung::query()->update(['ist_standard_fuer' => '[]']));
    expect($welche)->toThrow(MehrdeutigeVerbindung::class)
        ->and($this->shop()->in(fn () => Verbindungen::alle('shop.bestellungen', 1)->count()))->toBe(2);

    $this->shop()->rufe('POST', '/verbindungen/2/trennen');
    expect($welche())->toBe('https://manager.test');
});

it('behaelt den Standard beim Neuverbinden', function () {
    $this->verbindeShop();
    $this->verbindeShop();

    expect($this->shop()->verbindungen()[1]->ist_standard_fuer)->toBe(['shop.bestellungen']);
});

it('weigert sich, einen Weg ohne seine Einheit zu benutzen', function () {
    $this->verbindeShop();

    $this->shop()->in(function () {
        expect(fn () => Verbindungen::fuer('shop.bestellungen'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Verbindungen::fuer('gibt.es.nicht'))->toThrow(InvalidArgumentException::class);
    });
    $this->manager()->in(fn () => expect(fn () => Verbindungen::fuer('sfp.uebergabe', 1))->toThrow(InvalidArgumentException::class));
});
