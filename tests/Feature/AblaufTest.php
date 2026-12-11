<?php

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Peppermint\Verbindungen\Facades\Verbindungen;
use Peppermint\Verbindungen\Modelle\Anfrage;
use Peppermint\Verbindungen\Tests\Welt\Laden;
use Peppermint\Verbindungen\Tests\Welt\Produkt;

/** Der Weg, der klappen soll. */
it('verbindet Shop und Manager per Klick, in beide Richtungen', function () {
    $seite = $this->verbindeShop();

    expect($seite['meldung'])->toBe(['art' => 'erfolg', 'text' => 'Verbunden mit Manager.'])
        ->and($this->staende($this->shop()))->toBe(['aktiv'])
        ->and($this->staende($this->manager()))->toBe(['aktiv']);

    $s = $this->shop()->verbindungen()[0];
    $m = $this->manager()->verbindungen()[0];

    expect($s->kennung)->toBe($m->kennung)
        ->and($s->wege)->toBe(['eingang' => ['shop.bestandsmeldung'], 'ausgang' => ['shop.bestellungen']])
        ->and($m->wege)->toBe(['eingang' => ['shop.bestellungen'], 'ausgang' => ['shop.bestandsmeldung']]);

    $antwort = $this->bestelle();
    expect($antwort->status())->toBe(200)
        ->and($antwort->json())->toBe(['einheit' => '2', 'daten' => ['nr' => 7]]);

    $zurueck = $this->manager()->in(fn () => Verbindungen::fuer('shop.bestandsmeldung', 2)->client('shop.bestandsmeldung')->post('/api/verwaltung/stock', ['skus' => ['A1']]));
    expect($zurueck->json())->toBe(['einheit' => '1', 'daten' => ['skus' => ['A1']]]);
});

it('laesst sich auch vom Manager aus starten', function () {
    $this->shop();
    $seite = $this->verbinde($this->manager(), $this->shop(), 'shop:2', '1');

    expect($seite['meldung']['art'])->toBe('erfolg')
        ->and($this->bestelle()->json('einheit'))->toBe('2');
});

it('verbindet Manager und SFP ohne Einheit', function () {
    $this->sfp();
    $seite = $this->verbinde($this->manager(), $this->sfp());

    expect($seite['meldung']['art'])->toBe('erfolg');

    $antwort = $this->manager()->in(fn () => Verbindungen::fuer('sfp.uebergabe')->client('sfp.uebergabe')->post('/api/partner', ['name' => 'X']));
    expect($antwort->status())->toBe(200);
});

it('zeigt dem Zulassenden, worum es geht, in eigenen Worten', function () {
    $this->manager();
    $frage = $this->manager()->seite('GET', $this->starte($this->shop(), $this->manager(), 'shop:1'));

    expect($frage['schritt'])->toBe('frage')
        ->and($frage['name'])->toBe('Crewtex-Shop')
        ->and($frage['host'])->toBe('shop.test')
        ->and($frage['darf'])->toBe(['Bestellungen annehmen'])
        ->and($frage['im_gegenzug'])->toBe(['Bestand an den Shop melden'])
        ->and($frage['zuordnen']['vorschlag'])->toBe('2');
});

it('speichert keinen Schluessel im Klartext', function () {
    $this->verbindeShop();

    foreach ([$this->shop(), $this->manager()] as $p) {
        $klar = $p->in(fn () => [$p->verbindungen()[0]->ausgang_schluessel]);
        foreach ([$this->shop(), $this->manager()] as $q) {
            $inhalt = $q->in(fn () => json_encode([
                DB::table('verbindungen')->get(),
                DB::table('verbindungs_anfragen')->get(),
            ]));
            expect($inhalt)->not->toContain($klar[0]);
        }
    }
});

it('gibt weder in der Adresszeile noch auf der Seite einen Schluessel heraus', function () {
    $link = $this->starte($this->shop(), $this->manager(), 'shop:1');
    $zurueck = $this->erlaube($this->manager(), $link, '2');
    $seite = $this->shop()->seite('GET', $zurueck);

    foreach ([$this->shop(), $this->manager()] as $p) {
        $v = $p->verbindungen()[0];
        $geheim = $p->in(fn () => array_filter([$v->ausgang_schluessel, $v->eingang_hash, $v->signatur_eingang, $v->signatur_ausgang]));
        foreach ($geheim as $g) {
            expect($link.$zurueck.json_encode($seite).json_encode($p->in(fn () => $v->toArray())))->not->toContain($g);
        }
    }
});

it('legt beim Zulassen auf Wunsch eine neue Einheit an', function () {
    $this->manager(['test.kann_anlegen' => true]);
    $this->verbinde($this->shop(), $this->manager(), 'shop:1', 'neu');

    $neu = $this->manager()->in(fn () => Laden::query()->orderByDesc('id')->first());
    expect($neu->adresse)->toBe('https://shop.test')
        ->and($neu->slug)->toBe('crewtex')
        ->and($this->bestelle()->json('einheit'))->toBe((string) $neu->id);
});

it('legt keine neue Einheit an, wenn das Produkt das nicht kann', function () {
    $this->manager();
    $frage = $this->manager()->seite('GET', $this->starte($this->shop(), $this->manager(), 'shop:1'));
    $antwort = $this->manager()->rufe('POST', '/verbindungen/zulassen', ['vorgang' => $frage['vorgang'], 'einheit' => 'neu']);

    expect($antwort->getStatusCode())->toBe(403);
});

it('sagt bei Ablehnung beiden Seiten Bescheid und verbindet nichts', function () {
    $this->manager();
    $frage = $this->manager()->seite('GET', $this->starte($this->shop(), $this->manager(), 'shop:1'));
    $zurueck = Produkt::ziel($this->manager()->rufe('POST', '/verbindungen/zulassen/ablehnen', ['vorgang' => $frage['vorgang']]));
    $seite = $this->shop()->seite('GET', $zurueck);

    expect($seite['meldung']['text'])->toContain('abgelehnt')
        ->and($this->shop()->verbindungen())->toBe([])
        ->and($this->manager()->verbindungen())->toBe([]);
});

it('ersetzt beim erneuten Verbinden die alte Verbindung auf beiden Seiten', function () {
    $this->verbindeShop();
    $this->verbindeShop();

    expect($this->staende($this->shop()))->toBe(['getrennt', 'aktiv'])
        ->and($this->staende($this->manager()))->toBe(['getrennt', 'aktiv'])
        ->and($this->bestelle()->status())->toBe(200);
});

it('laesst keine halbe Verbindung stehen, wenn die Gegenprobe scheitert', function () {
    $zurueck = $this->erlaube($this->manager(), $this->starte($this->shop(), $this->manager(), 'shop:1'), '2');
    $this->welt->dazwischen = fn ($r) => str_ends_with($r->url(), '/stand') ? Factory::response('kaputt', 500) : null;
    $seite = $this->shop()->seite('GET', $zurueck);

    expect($seite['meldung']['art'])->toBe('fehler')
        ->and($this->shop()->verbindungen())->toBe([])
        ->and($this->manager()->verbindungen())->toBe([]);
});

it('laesst eine unbestaetigte Verbindung nach zehn Minuten verfallen', function () {
    $zurueck = $this->erlaube($this->manager(), $this->starte($this->shop(), $this->manager(), 'shop:1'), '2');
    $this->welt->dazwischen = fn ($r) => preg_match('#/(stand|trennen)$#', $r->url()) ? Factory::response('', 500) : null;
    $this->shop()->seite('GET', $zurueck);
    $this->welt->dazwischen = null;
    expect($this->staende($this->manager()))->toBe(['unbestaetigt']);

    Carbon::setTestNow(now()->addMinutes(11));
    $this->manager()->in(fn () => Anfrage::raeumeAuf());
    expect($this->manager()->verbindungen())->toBe([]);
});

it('raeumt Anfragen nach einem Tag auf', function () {
    $this->starte($this->shop(), $this->manager(), 'shop:1');
    Carbon::setTestNow(now()->addHours(25));
    $this->starte($this->shop(), $this->manager(), 'shop:1');

    expect($this->shop()->in(fn () => Anfrage::count()))->toBe(1);
});
