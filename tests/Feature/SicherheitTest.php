<?php

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Peppermint\SystemBridge\Adresse;
use Peppermint\SystemBridge\Facades\Verbindungen;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Geheim;
use Peppermint\SystemBridge\Modelle\Anfrage;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Signatur;
use Peppermint\SystemBridge\Tests\Welt\FesteNamen;
use Peppermint\SystemBridge\Tests\Welt\Laden;
use Peppermint\SystemBridge\Tests\Welt\ManagerProvider;
use Peppermint\SystemBridge\Tests\Welt\OhneGateProvider;
use Peppermint\SystemBridge\Tests\Welt\Produkt;
use Peppermint\SystemBridge\Tests\Welt\ShopProvider;

/** Query-Teile einer Adresse. */
function teile(string $url): array
{
    parse_str(parse_url($url, PHP_URL_QUERY), $q);

    return $q;
}

/** Löst einen Code direkt beim Manager ein, wie ein Server es täte. */
function loeseEin(Produkt $manager, Produkt $als, string $code, string $pruefwort, ?string $von = null)
{
    return $als->in(fn () => Http::post($manager->adresse.'/api/verbindungen/einloesen', [
        'code' => $code, 'pruefwort' => $pruefwort, 'von' => $von ?? $als->adresse, 'schluessel' => str_repeat('x', 43), 'geheimnis' => str_repeat('y', 43),
    ]));
}

/** Bis zum Einmal-Code: [Rückkehr-Adresse, Code, Prüfwort]. */
function bisCode($test): array
{
    $zurueck = $test->erlaube($test->manager(), $test->starte($test->shop(), $test->manager(), 'shop:1'), '2');
    $wort = $test->shop()->in(fn () => Anfrage::query()->latest('id')->first()->pkce_pruefwort);

    return [$zurueck, teile($zurueck)['code'], $wort];
}

// ---- Einmal-Code -------------------------------------------------------

it('nimmt einen abgelaufenen Code nicht an', function () {
    [, $code, $wort] = bisCode($this);
    Carbon::setTestNow(now()->addSeconds(61));

    expect(loeseEin($this->manager(), $this->shop(), $code, $wort)->status())->toBe(400)
        ->and($this->manager()->verbindungen())->toBe([]);
});

it('sperrt die Verbindung, wenn der Code ein zweites Mal kommt', function () {
    [$zurueck, $code, $wort] = bisCode($this);
    $this->shop()->seite('GET', $zurueck);
    expect($this->bestelle()->status())->toBe(200);

    expect(loeseEin($this->manager(), $this->shop(), $code, $wort)->status())->toBe(400)
        ->and($this->staende($this->manager()))->toBe(['getrennt'])
        ->and($this->bestelle()->status())->toBe(401);
});

it('laesst von zwei gleichzeitigen Aufrufen nur einen durch', function () {
    [, $code, $wort] = bisCode($this);

    // Der andere kommt genau zwischen Lesen und Markieren dran.
    $this->manager()->in(fn () => DB::listen(function ($q) {
        static $einmal = false;
        if (! $einmal && str_starts_with($q->sql, 'select') && str_contains($q->sql, 'code_hash')) {
            $einmal = true;
            DB::table('verbindungs_anfragen')->whereNotNull('code_hash')->update(['benutzt_am' => now()]);
        }
    }));

    expect(loeseEin($this->manager(), $this->shop(), $code, $wort)->status())->toBe(400)
        ->and($this->manager()->verbindungen())->toBe([]);
});

it('verlangt das richtige PKCE-Pruefwort', function () {
    [, $code] = bisCode($this);

    expect(loeseEin($this->manager(), $this->shop(), $code, Geheim::neu())->status())->toBe(400)
        ->and($this->manager()->verbindungen())->toBe([]);
});

it('bindet den Code an die Adresse, fuer die er ausgestellt wurde', function () {
    [, $code, $wort] = bisCode($this);

    expect(loeseEin($this->manager(), $this->shop(), $code, $wort, 'https://boese.test')->status())->toBe(400)
        ->and($this->manager()->verbindungen())->toBe([]);
});

it('verraet in der Auskunft weder Pruefwort noch state', function () {
    $q = teile($this->starte($this->shop(), $this->manager(), 'shop:1'));
    $wort = $this->shop()->in(fn () => Anfrage::first()->pkce_pruefwort);
    $text = $this->manager()->in(fn () => Http::get('https://shop.test/api/verbindungen/anfragen/'.$q['anfrage']))->body();

    expect($text)->toContain('pkce_summe')->not->toContain($wort)->not->toContain($q['state']);
});

it('gibt ueber eine abgelaufene Anfrage keine Auskunft', function () {
    $q = teile($this->starte($this->shop(), $this->manager(), 'shop:1'));
    $this->manager();
    Carbon::setTestNow(now()->addMinutes(11));

    expect($this->manager()->in(fn () => Http::get('https://shop.test/api/verbindungen/anfragen/'.$q['anfrage']))->status())->toBe(404);
});

// ---- Rückkehr ----------------------------------------------------------

it('nimmt eine Rueckkehr mit falschem state nicht an', function () {
    [$zurueck] = bisCode($this);
    $seite = $this->shop()->seite('GET', str_replace(teile($zurueck)['state'], Geheim::neu(), $zurueck));

    expect($seite['meldung']['art'])->toBe('fehler')->and($this->shop()->verbindungen())->toBe([]);
});

it('nimmt eine Rueckkehr in einem anderen Browser nicht an', function () {
    [$zurueck] = bisCode($this);
    $this->shop()->neuerBrowser();

    expect($this->shop()->seite('GET', $zurueck)['meldung']['art'])->toBe('fehler')->and($this->shop()->verbindungen())->toBe([]);
});

it('nimmt eine Rueckkehr einer anderen Person nicht an', function () {
    [$zurueck] = bisCode($this);
    $this->shop()->meldeAn(['id' => 2, 'admin' => true]);

    expect($this->shop()->seite('GET', $zurueck)['meldung']['art'])->toBe('fehler')->and($this->shop()->verbindungen())->toBe([]);
});

it('nimmt eine Rueckkehr von einem anderen System nicht an', function () {
    [$zurueck] = bisCode($this);
    $seite = $this->shop()->seite('GET', str_replace(urlencode('https://manager.test'), urlencode('https://sfp.test'), $zurueck));

    expect($seite['meldung']['text'])->toContain('anderen System')
        ->and($this->shop()->verbindungen())->toBe([])
        ->and($this->welt->pfadeAn('https://manager.test'))->toBe([]);
});

it('schickt den Code nur an den festen Pfad der angefragten Herkunft', function () {
    [$zurueck] = bisCode($this);

    expect($zurueck)->toStartWith('https://shop.test/verbindungen/zurueck?');
});

it('laesst sich mit einem veraenderten Link nicht auf ein anderes System lenken', function () {
    $this->sfp();
    $link = $this->starte($this->shop(), $this->manager(), 'shop:1');
    $seite = $this->manager()->seite('GET', str_replace(urlencode('https://shop.test'), urlencode('https://sfp.test'), $link));

    expect($seite['schritt'])->toBe('fehler');
});

it('lehnt eine Anfrage ab, die fuer ein anderes System bestimmt war', function () {
    $this->sfp();
    $q = parse_url($this->starte($this->shop(), $this->sfp(), 'shop:1'), PHP_URL_QUERY);
    $seite = $this->manager()->seite('GET', '/verbindungen/zulassen?'.$q);

    expect($seite['schritt'])->toBe('fehler')->and($seite['text'])->toContain('anderes System');
});

it('nimmt keinen fremden Vorgang an', function () {
    $this->manager();
    $this->manager()->seite('GET', $this->starte($this->shop(), $this->manager(), 'shop:1'));

    expect($this->manager()->rufe('POST', '/verbindungen/zulassen', ['vorgang' => 'x', 'einheit' => '2'])->getStatusCode())->toBe(419);
});

it('laesst sich nicht von einer fremden Seite aus ausloesen', function (string $pfad) {
    $this->verbindeShop();
    $this->manager()->herkunft = 'cross-site';

    expect($this->manager()->rufe('POST', $pfad)->getStatusCode())->toBe(419);
})->with(['/verbindungen/zulassen', '/verbindungen/anfragen', '/verbindungen/1/trennen']);

it('laesst sich nicht einbetten und verraet seine Adresse nicht weiter', function () {
    $k = $this->manager()->rufe('GET', $this->starte($this->shop(), $this->manager(), 'shop:1'))->headers;

    expect($k->get('X-Frame-Options'))->toBe('DENY')
        ->and($k->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($k->get('Cache-Control'))->toContain('no-store');
});

// ---- Adressen ----------------------------------------------------------

it('ruft bei einer unbekannten Adresse nichts ab, bevor der Name abgetippt ist', function () {
    $fremd = $this->welt->baue('https://fremd.example', ShopProvider::class);
    $fremd->in(fn () => Laden::create(['name' => 'F', 'slug' => 'f']));
    $this->manager();
    $link = $this->starte($fremd, $this->manager(), 'shop:1');

    $seite = $this->manager()->seite('GET', $link);
    expect($seite['schritt'])->toBe('unbekannt')->and($seite['host'])->toBe('fremd.example')->and($this->welt->verkehr)->toBe([]);

    $falsch = $this->manager()->seite('POST', '/verbindungen/zulassen/bestaetigen', [...teile($link), 'host' => 'anders.example']);
    expect($falsch['schritt'])->toBe('unbekannt')->and($falsch['fehler_felder'])->toHaveKey('host')->and($this->welt->verkehr)->toBe([]);

    $richtig = $this->manager()->seite('POST', '/verbindungen/zulassen/bestaetigen', [...teile($link), 'host' => 'fremd.example']);
    expect($richtig['schritt'])->toBe('frage')->and($this->welt->verkehr)->not->toBe([]);

    // Gilt nur für diesen einen Vorgang.
    expect($this->manager()->seite('GET', $this->starte($fremd, $this->manager(), 'shop:1'))['schritt'])->toBe('unbekannt');
});

it('laesst auch den Startenden eine unbekannte Adresse abtippen', function () {
    $ohne = $this->shop()->seite('POST', '/verbindungen/anfragen', ['adresse' => 'https://fremd.example', 'einheit' => 'shop:1']);
    expect($ohne['fehler_felder'])->toHaveKey('host')->and($this->shop()->in(fn () => Anfrage::count()))->toBe(0);

    $mit = $this->shop()->rufe('POST', '/verbindungen/anfragen', ['adresse' => 'https://fremd.example', 'host' => 'fremd.example', 'einheit' => 'shop:1']);
    expect(Produkt::ziel($mit))->toStartWith('https://fremd.example/verbindungen/zulassen?');
});

it('bietet das eigene System nicht als Ziel an', function () {
    // Eigene Adresse unter fremdem Namen, eigener Name unter der Adresse aus dem Betrieb (DevStack).
    $manager = $this->manager(['system-bridge.bekannt' => [
        ['name' => 'Altname', 'adresse' => 'https://manager.test'],
        ['name' => 'Manager', 'adresse' => 'https://manager.betrieb.test'],
        ['name' => 'Shop', 'adresse' => 'https://shop.test'],
    ]]);

    expect($manager->in(fn () => app(Adresse::class)->bekannte()))->toBe(['https://shop.test' => 'Shop'])
        ->and($manager->seite('GET', '/verbindungen')['ziele'])->toBe([['name' => 'Shop', 'adresse' => 'https://shop.test']]);
});

it('lehnt eine Verbindung mit sich selbst ab', function () {
    $manager = $this->manager();

    $start = $manager->seite('POST', '/verbindungen/anfragen', ['adresse' => 'https://manager.test', 'host' => 'manager.test', 'einheit' => 'shop:1']);
    expect($start['fehler_felder']['adresse'] ?? null)->toContain('sich selbst')
        ->and($manager->in(fn () => Anfrage::count()))->toBe(0);

    $link = '/verbindungen/zulassen?'.http_build_query(['von' => 'https://manager.test', 'anfrage' => str_repeat('a', 30), 'state' => str_repeat('s', 30)]);
    $zulassen = $manager->seite('GET', $link);
    expect($zulassen['schritt'])->toBe('fehler')->and($zulassen['text'])->toContain('sich selbst')
        ->and($this->welt->verkehr)->toBe([]);
});

it('vertraut einer getrennten Gegenstelle nicht weiter', function () {
    $fremd = $this->welt->baue('https://fremd.example', ManagerProvider::class);
    $this->shop()->in(fn () => Verbindung::create([
        'kennung' => fake()->uuid(), 'gegenstelle_produkt' => 'x', 'gegenstelle_name' => 'x', 'gegenstelle_adresse' => 'https://fremd.example',
        'eigene_adresse' => 'https://shop.test', 'wege' => [], 'stand' => 'aktiv',
    ]));
    $kennt = fn () => $this->shop()->in(fn () => app(Adresse::class)->istBekannt('https://fremd.example'));

    expect($kennt())->toBeTrue();
    $this->shop()->rufe('POST', '/verbindungen/1/trennen');
    expect($kennt())->toBeFalse();
});

it('nimmt nur saubere https-Adressen', function (string $adresse) {
    $this->shop()->in(fn () => expect(fn () => Adresse::pruefe($adresse))->toThrow(VerbindungFehler::class));
})->with([
    'http://manager.test', 'https://manager.test:8443', 'https://a:b@manager.test', 'https://manager.test/pfad', 'https://manager.test?x=1',
    'https://manager.test#x', 'https://127.0.0.1', 'https://[::1]', 'https://localhost', 'https://gut.test\\@boese.test', 'javascript:alert(1)',
    '//manager.test', 'https://mänäger.test', "https://manager.test\n.boese.test", '',
]);

it('laesst sich nicht ins interne Netz schicken', function (string $ip) {
    FesteNamen::$ips['shop.test'] = ['93.184.216.34', $ip];
    $seite = $this->manager()->seite('GET', $this->starte($this->shop(), $this->manager(), 'shop:1'));

    expect($seite['schritt'])->toBe('fehler')->and($this->welt->verkehr)->toBe([]);
})->with(['127.0.0.1', '10.0.0.1', '192.168.1.1', '169.254.169.254', '100.97.56.232', '::1', 'fd00::1', '::ffff:127.0.0.1']);

it('folgt beim Verbinden keiner Weiterleitung', function () {
    $this->sfp();
    $link = $this->starte($this->shop(), $this->manager(), 'shop:1');
    $this->welt->dazwischen = fn ($r, $an) => $an === 'https://shop.test' ? Factory::response('', 302, ['Location' => 'https://sfp.test/api/verbindungen/anfragen/x']) : null;

    expect($this->manager()->seite('GET', $link)['schritt'])->toBe('fehler')
        ->and($this->welt->pfadeAn('https://sfp.test'))->toBe([]);
});

it('liest hoechstens 64 KB', function () {
    $link = $this->starte($this->shop(), $this->manager(), 'shop:1');
    $echt = $this->manager()->in(fn () => Http::get('https://shop.test/api/verbindungen/anfragen/'.teile($link)['anfrage']))->json();
    $this->welt->dazwischen = fn ($r, $an) => Factory::response($echt + ['ballast' => str_repeat('x', 70000)]);

    expect($this->manager()->seite('GET', $link)['schritt'])->toBe('fehler');
});

// ---- Rechte ------------------------------------------------------------

it('registriert ohne Gate keine einzige Route', function () {
    $p = $this->welt->baue('https://leer.test', OhneGateProvider::class);
    $namen = $p->in(fn () => collect(Route::getRoutes()->getRoutes())->map->uri()->filter(fn ($u) => str_contains($u, 'verbindungen'))->values()->all());

    expect($namen)->toBe([]);
});

it('schickt Unangemeldete zur Anmeldung', function () {
    $link = $this->starte($this->shop(), $this->manager(), 'shop:1');
    $this->manager()->meldeAb();
    $antwort = $this->manager()->rufe('GET', $link);

    expect($antwort->headers->get('Location'))->toBe('https://manager.test/login')->and($this->welt->verkehr)->toBe([]);
});

it('laesst ohne Recht nichts zu', function (string $methode, string $pfad) {
    $this->verbindeShop();
    $this->manager()->meldeAn(['id' => 3]);

    expect($this->manager()->rufe($methode, $pfad)->getStatusCode())->toBe(403)
        ->and($this->staende($this->manager()))->toBe(['aktiv']);
})->with([
    ['GET', '/verbindungen'], ['POST', '/verbindungen/anfragen'], ['GET', '/verbindungen/zurueck'], ['GET', '/verbindungen/zulassen'],
    ['POST', '/verbindungen/zulassen'], ['POST', '/verbindungen/1/pruefen'], ['POST', '/verbindungen/1/erneuern'], ['POST', '/verbindungen/1/standard'], ['POST', '/verbindungen/1/trennen'],
]);

it('laesst einen Kunden-Admin nur an den eigenen Shop', function () {
    $this->verbindeShop();
    $this->verbinde($this->shop(), $this->manager(), 'shop:2', '1');
    $this->shop()->meldeAn(['id' => 9, 'laeden' => [2]]);

    $seite = $this->shop()->seite('GET', '/verbindungen');
    expect(array_column($seite['verbindungen'], 'einheit'))->toBe(['Vereinsshop'])
        ->and(array_column($seite['einheiten'], 'wert'))->toBe(['shop:2']);

    foreach (['pruefen', 'erneuern', 'trennen', 'standard'] as $tat) {
        expect($this->shop()->rufe('POST', "/verbindungen/1/{$tat}", ['weg' => 'shop.bestellungen'])->getStatusCode())->toBe(403);
    }

    expect($this->shop()->rufe('POST', '/verbindungen/anfragen', ['adresse' => 'https://manager.test', 'einheit' => 'shop:1'])->getStatusCode())->toBe(403)
        ->and($this->staende($this->shop()))->toBe(['aktiv', 'aktiv']);
});

it('laesst beim Zulassen nur Einheiten zuordnen, fuer die man das Recht hat', function () {
    $this->manager()->meldeAn(['id' => 9, 'laeden' => [1]]);
    $frage = $this->manager()->seite('GET', $this->starte($this->shop(), $this->manager(), 'shop:1'));

    expect(array_column($frage['zuordnen']['auswahl'], 'id'))->toBe(['1'])
        ->and($this->manager()->rufe('POST', '/verbindungen/zulassen', ['vorgang' => $frage['vorgang'], 'einheit' => '2'])->getStatusCode())->toBe(403);
});

// ---- Wege --------------------------------------------------------------

it('laesst nur erteilte Wege herein', function () {
    $this->verbindeShop();
    $this->manager()->in(fn () => Verbindung::query()->update(['wege' => json_encode(['eingang' => ['etwas.anderes'], 'ausgang' => []])]));

    expect($this->bestelle()->status())->toBe(403)->and($this->staende($this->shop()))->toBe(['aktiv']);
});

it('versteht leere Wege als KEINEN Zugriff', function () {
    $this->verbindeShop();
    $leer = ['wege' => json_encode([])];
    $this->manager()->in(fn () => Verbindung::query()->update($leer));
    expect($this->bestelle()->status())->toBe(403);

    $this->shop()->in(fn () => Verbindung::query()->update($leer));
    expect($this->bestelle())->toBeNull();

    $v = $this->shop()->verbindungen()[0];
    $this->shop()->in(fn () => expect(fn () => $v->client('shop.bestellungen'))->toThrow(VerbindungFehler::class));
});

it('gibt der Gegenseite nie mehr als angefragt', function () {
    [$zurueck] = bisCode($this);
    $this->welt->dazwischen = function ($r) {
        if (! str_ends_with($r->url(), '/einloesen')) {
            return null;
        }
        $this->welt->dazwischen = null;
        $echt = json_decode($this->manager()->server($r)->getContent(), true);

        return Factory::response([...$echt, 'ruft' => [...$echt['ruft'], 'geheim.alles']]);
    };
    $this->shop()->seite('GET', $zurueck);

    expect($this->shop()->verbindungen()[0]->eingang())->toBe(['shop.bestandsmeldung']);
});

it('laesst ohne oder mit fremdem Schluessel nicht herein', function (?string $schluessel) {
    $this->verbindeShop();
    $antwort = $this->shop()->in(fn () => Http::withHeaders($schluessel === null ? [] : ['Authorization' => 'Bearer '.$schluessel])->post('https://manager.test/api/shop/orders'));

    expect($antwort->status())->toBe(401);
})->with([null, '', 'falsch']);

it('laesst eine unbestaetigte Verbindung auf keinen Weg', function () {
    [, $code, $wort] = bisCode($this);
    $schluessel = loeseEin($this->manager(), $this->shop(), $code, $wort)->json('schluessel');
    $antwort = $this->shop()->in(fn () => Http::withToken($schluessel)->post('https://manager.test/api/shop/orders'));

    expect($antwort->status())->toBe(503);
});

it('ordnet jeden Schluessel genau seiner Einheit zu', function () {
    $this->verbindeShop();
    $this->verbinde($this->shop(), $this->manager(), 'shop:2', '1');

    expect($this->bestelle(1)->json('einheit'))->toBe('2')
        ->and($this->bestelle(2)->json('einheit'))->toBe('1');
});

it('gibt fuer eine nicht verbundene Einheit keine Verbindung her', function () {
    $this->verbindeShop();

    expect($this->bestelle(2))->toBeNull();
});

it('ruht in einer kopierten Datenbank, hinaus wie herein', function () {
    $this->verbindeShop();
    $this->shop()->in(fn () => config(['app.url' => 'https://staging.test']));
    expect($this->bestelle())->toBeNull();
    $this->shop()->in(fn () => config(['app.url' => 'https://shop.test']));

    // Herein: abgewiesen, aber die Gegenseite hält das nicht für „getrennt“.
    $this->manager()->in(fn () => config(['app.url' => 'https://staging.test']));
    expect($this->bestelle()->status())->toBe(503)->and($this->staende($this->shop()))->toBe(['aktiv']);
});

it('faellt nach dem Trennen auf nichts zurueck', function () {
    $this->verbindeShop();
    $this->shop()->in(fn () => config(['services.verwaltung.url' => 'https://manager.test', 'services.verwaltung.token' => 'alt']));
    $this->shop()->rufe('POST', '/verbindungen/1/trennen');
    $this->welt->verkehr = [];

    expect($this->bestelle())->toBeNull()->and($this->welt->verkehr)->toBe([]);
    $v = $this->shop()->verbindungen()[0];
    $this->shop()->in(fn () => expect(fn () => $v->client('shop.bestellungen'))->toThrow(VerbindungFehler::class));
});

it('drosselt auch Fehlversuche', function () {
    $this->manager();
    $letzter = $this->shop()->in(function () {
        foreach (range(1, 61) as $i) {
            $s = Http::post('https://manager.test/api/verbindungen/einloesen', [])->status();
        }

        return $s;
    });

    expect($letzter)->toBe(429);
});

// ---- Signatur ----------------------------------------------------------

it('prueft die Unterschrift ueber Rumpf und Zeit', function (Closure $aendere) {
    $this->verbindeShop();
    $v = $this->manager()->verbindungen()[0];
    $geheimnis = $this->manager()->in(fn () => $v->signatur_ausgang);
    $rumpf = '{"skus":["A1"]}';
    $zeit = now()->getTimestamp();
    [$kopf, $rumpf] = $aendere(['Verbindung-Kennung' => $v->kennung, 'Webhook-Timestamp' => (string) $zeit, 'Webhook-Signature' => Signatur::bilde($geheimnis, $zeit, $rumpf)], $rumpf, $geheimnis);

    $antwort = $this->manager()->in(fn () => Http::withHeaders($kopf)->withBody($rumpf, 'application/json')->post('https://shop.test/api/verwaltung/stock'));
    expect($antwort->status())->toBe(401);
})->with([
    'anderer Rumpf' => [fn ($k, $r) => [$k, '{"skus":["B2"]}']],
    'falsches Geheimnis' => [fn ($k, $r) => [[...$k, 'Webhook-Signature' => Signatur::bilde('anders', (int) $k['Webhook-Timestamp'], $r)], $r]],
    'zu alt' => [fn ($k, $r, $g) => [[...$k, 'Webhook-Timestamp' => (string) ($k['Webhook-Timestamp'] - 301), 'Webhook-Signature' => Signatur::bilde($g, $k['Webhook-Timestamp'] - 301, $r)], $r]],
    'keine Unterschrift' => [fn ($k, $r) => [['Verbindung-Kennung' => $k['Verbindung-Kennung']], $r]],
    'keine Kennung' => [fn ($k, $r) => [array_diff_key($k, ['Verbindung-Kennung' => 1]), $r]],
]);

it('nimmt auf einem signierten Weg keinen blossen Schluessel', function () {
    $this->verbindeShop();
    $v = $this->manager()->verbindungen()[0];
    $antwort = $this->manager()->in(fn () => Http::withToken($v->ausgang_schluessel)->post('https://shop.test/api/verwaltung/stock'));

    expect($antwort->status())->toBe(401);
});

// ---- Einheit der Verbindung --------------------------------------------

/** Setzt die Einheit einer Verbindung von Hand, wie es der Klick-Ablauf nie täte. */
function umhaengen(Produkt $p, ?string $typ, ?string $id): void
{
    $p->in(fn () => Verbindung::query()->update(['einheit_type' => $typ, 'einheit_id' => $id]));
}

/** Manager → SFP über die Verbindung des Managers, wie sie ist. */
function uebergebe($test)
{
    return $test->manager()->in(fn () => Verbindungen::fuer('sfp.uebergabe')->client('sfp.uebergabe')->post('/api/partner', ['name' => 'X']));
}

/** Manager → Shop, signiert. */
function meldeBestand($test)
{
    return $test->manager()->in(fn () => Verbindungen::fuer('shop.bestandsmeldung', 2)->client('shop.bestandsmeldung')->post('/api/verwaltung/stock', ['skus' => ['A1']]));
}

it('laesst einen Weg der ganzen Installation nicht ueber eine Verbindung mit Einheit', function (string $typ) {
    $this->verbinde($this->manager(), $this->sfp());
    expect(uebergebe($this)->status())->toBe(200);

    umhaengen($this->sfp(), $typ, '1');

    expect(uebergebe($this)->status())->toBe(403);
})->with(['partner', 'shop']);

it('laesst einen Weg einer Einheit nur ueber eine Verbindung derselben Einheit', function (?string $typ) {
    $this->verbindeShop();
    expect($this->bestelle()->status())->toBe(200);

    umhaengen($this->manager(), $typ, $typ === null ? null : '2');

    expect($this->bestelle()->status())->toBe(403);
})->with(['ganze Installation' => [null], 'andere Einheit' => ['partner']]);

it('prueft die Einheit auch auf einem signierten Weg', function (?string $typ) {
    $this->verbindeShop();
    expect(meldeBestand($this)->status())->toBe(200);

    umhaengen($this->shop(), $typ, $typ === null ? null : '1');

    expect(meldeBestand($this)->status())->toBe(403);
})->with(['ganze Installation' => [null], 'andere Einheit' => ['partner']]);

it('gibt keinen Client fuer einen Weg einer anderen Einheit heraus', function () {
    $this->verbindeShop();
    umhaengen($this->shop(), null, null);
    $v = $this->shop()->verbindungen()[0];

    $this->shop()->in(fn () => expect(fn () => $v->client('shop.bestellungen'))->toThrow(VerbindungFehler::class, 'gilt nicht für diese Verbindung'));
});
