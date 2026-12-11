<?php

/**
 * Gegenprobe: baut jeden Riegel einzeln aus und verlangt, dass der zugehörige
 * Test ROT wird. Aufruf: `composer gegenprobe`. Stellt jede Datei wieder her.
 *
 * Die Suchstelle muss GENAU einmal vorkommen, sonst hätte die Probe womöglich
 * etwas anderes getroffen.
 */
$wurzel = dirname(__DIR__);

// [Riegel, Datei, Stelle, Ersatz, Test]
$proben = [
    ['Code läuft ab', 'src/Modelle/Anfrage.php', "            ->where('gueltig_bis', '>', now())\n            ->update", '            ->update', 'abgelaufenen Code'],
    ['Code doppelt sperrt', 'src/Ablauf/Zulassen.php', "if (\$anfrage->benutzt_am !== null) {\n            \$this->sperre(\$anfrage);\n", "if (\$anfrage->benutzt_am !== null) {\n", 'ein zweites Mal kommt'],
    ['Code gleichzeitig doppelt', 'src/Modelle/Anfrage.php', "            ->whereNull('benutzt_am')\n", '', 'zwei gleichzeitigen'],
    ['PKCE', 'src/Ablauf/Zulassen.php', "! hash_equals(\$anfrage->pkce_summe, Geheim::summe(\$daten['pruefwort']))", 'false', 'PKCE-Pruefwort'],
    ['Code an Adresse gebunden', 'src/Ablauf/Zulassen.php', "! hash_equals(\$anfrage->gegenstelle_adresse, \$daten['von'])", 'false', 'bindet den Code an die Adresse'],
    ['Auskunft läuft ab', 'src/Ablauf/Verbinden.php', '$anfrage === null || ! $anfrage->offen()', '$anfrage === null', 'abgelaufene Anfrage keine Auskunft'],
    ['state', 'src/Ablauf/Verbinden.php', "            ->where('state_hash', Geheim::hash(\$state))\n", '', 'falschem state', ['src/Http/Controllers/SeiteController.php', 'in_array($state, $eigene, true) ?', 'true ?']],
    ['state an Browser gebunden', 'src/Http/Controllers/SeiteController.php', 'in_array($state, $eigene, true) ?', 'true ?', 'in einem anderen Browser'],
    ['state an Person gebunden', 'src/Ablauf/Verbinden.php', "            ->where('person', Person::schluessel())\n", '', 'einer anderen Person'],
    ['andere Rückkehradresse', 'src/Http/Controllers/SeiteController.php', "\$request->query('von') !== \$anfrage->gegenstelle_adresse", 'false', 'Rueckkehr von einem anderen System'],
    ['Anfrage für uns bestimmt', 'src/Ablauf/Zulassen.php', "\$a['an'] !== Adresse::eigene()", 'false', 'fuer ein anderes System bestimmt'],
    ['unbekannter Host (Zulassen)', 'src/Http/Controllers/ZulassenController.php', '! $this->adresse->istBekannt($von) &&', 'false &&', 'nichts ab, bevor der Name'],
    ['unbekannter Host (abgetippt stimmt)', 'src/Http/Controllers/ZulassenController.php', "trim((string) \$request->string('host')) !== Adresse::host(\$von)", 'false', 'nichts ab, bevor der Name'],
    ['unbekannter Host (Verbinden)', 'src/Http/Controllers/SeiteController.php', '! $this->adresse->istBekannt($adresse) &&', 'false &&', 'auch den Startenden'],
    ['eigene Adresse kein Ziel', 'src/Adresse.php', '! self::istEigene($adresse)', 'true', 'eigene System nicht als Ziel'],
    ['eigener Name kein Ziel', 'src/Adresse.php', "\$eintrag['name'] === \$ich", 'false', 'eigene System nicht als Ziel'],
    ['nicht mit sich selbst (Verbinden)', 'src/Ablauf/Verbinden.php', '$adresse === $eigene', 'false', 'mit sich selbst ab'],
    ['nicht mit sich selbst (Zulassen)', 'src/Http/Controllers/ZulassenController.php', '$von === Adresse::eigene()', 'false', 'mit sich selbst ab'],
    ['getrennte sind nicht bekannt', 'src/Adresse.php', "->where('stand', Stand::Aktiv)", '', 'getrennten Gegenstelle nicht weiter'],
    ['nur https', 'src/Adresse.php', "\$schema === 'https' ||", "in_array(\$schema, ['https', 'http']) ||", 'saubere https'],
    ['nur öffentliche IPs', 'src/Netz/Namensaufloesung.php', ', FILTER_FLAG_GLOBAL_RANGE', '', 'interne Netz'],
    ['keine Weiterleitungen', 'src/Netz/Postbote.php', "            ->withoutRedirecting()\n", '', 'keiner Weiterleitung'],
    ['64 KB', 'src/Netz/Postbote.php', 'strlen($antwort->body()) > self::HOECHSTENS ? null :', '', 'hoechstens 64'],
    ['fremder Vorgang', 'src/Http/Controllers/ZulassenController.php', " && hash_equals(\$v['id'], (string) \$request->string('vorgang'))", '', 'keinen fremden Vorgang'],
    ['nicht einbettbar', 'src/Http/Middleware/DarfVerwalten.php', "        \$antwort->headers->set('X-Frame-Options', 'DENY');\n", '', 'nicht einbetten'],
    ['ohne Gate keine Routen', 'src/SystemBridgeServiceProvider.php', ' || ! Gate::has(Zugang::RECHT)', '', 'ohne Gate'],
    ['ohne Recht', 'src/Http/Middleware/DarfVerwalten.php', '        abort_unless($this->zugang->darfIrgendetwas(), 403);', '', 'ohne Recht nichts zu'],
    ['Kunden-Admin: fremde Verbindung', 'src/Http/Controllers/SeiteController.php', '        abort_unless($this->darf($v), 403);', '', 'Kunden-Admin'],
    ['Kunden-Admin: Liste', 'src/Http/Controllers/SeiteController.php', '            ->filter(fn (Verbindung $v): bool => $this->darf($v))', '', 'Kunden-Admin'],
    ['Kunden-Admin: starten', 'src/Http/Controllers/SeiteController.php', '        abort_unless($this->zugang->darf($einheit), 403);', '', 'Kunden-Admin'],
    ['Zulassen: Recht an der Einheit', 'src/Http/Controllers/ZulassenController.php', '            abort_unless($this->zugang->darf($einheit), 403);', '', 'nur Einheiten zuordnen'],
    ['Zulassen: neu nur wenn möglich', 'src/Http/Controllers/ZulassenController.php', '$this->verzeichnis->quelle($typ)->kannAnlegen() && $this->zugang->darf(null), 403', 'true, 403', 'keine neue Einheit'],
    ['Weg nicht erteilt', 'src/Http/Middleware/PrueftVerbindung.php', '! in_array($weg, $v->eingang(), true)', 'false', 'nur erteilte Wege'],
    ['leere Wege = kein Zugriff', 'src/Http/Middleware/PrueftVerbindung.php', '! in_array($weg, $v->eingang(), true)', '$v->eingang() !== [] && ! in_array($weg, $v->eingang(), true)', 'leere Wege'],
    ['leere Wege ausgehend', 'src/Netz/Leitung.php', '! in_array($weg, $v->ausgang(), true)', 'false', 'leere Wege'],
    ['nie mehr als angefragt', 'src/Ablauf/Verbinden.php', "array_values(array_intersect(\$anfrage->wege['bietet'], \$antwort['ruft']))", "\$antwort['ruft']", 'nie mehr als angefragt'],
    ['unbestätigt', 'src/Http/Middleware/PrueftVerbindung.php', '            if ($v->stand !== Stand::Aktiv) {', '            if (false) {', 'unbestaetigte Verbindung auf keinen'],
    ['getrennt (Schlüssel tot)', 'src/Modelle/Verbindung.php', "            'eingang_hash' => null,\n", '', 'trennt auf beiden Seiten', ['src/Http/Middleware/PrueftVerbindung.php', 'default => null,', 'default => $v,']],
    ['getrennt: Gegenseite erfährt es', 'src/Ablauf/Pflege.php', "\$this->postbote->sende(\$v->gegenstelle_adresse, '/api/verbindungen/trennen', [], \$schluessel);", '', 'trennt auf beiden Seiten'],
    ['Schlüssel der falschen Einheit', 'src/Verzeichnis.php', "            ->where('einheit_id', \$einheit instanceof Model ? (string) \$einheit->getKey() : (\$einheit === null ? null : (string) \$einheit))\n", '', 'nicht verbundene Einheit'],
    ['kopierte Datenbank hinaus', 'src/Verzeichnis.php', ' && ! $v->ruht()', '', 'kopierten Datenbank'],
    ['kopierte Datenbank herein', 'src/Http/Middleware/PrueftVerbindung.php', 'if ($v->ruht()) {', 'if (false) {', 'kopierten Datenbank'],
    ['Trennen fällt nicht zurück', 'src/Verzeichnis.php', "            ->where('stand', Stand::Aktiv)\n", '', 'auf nichts zurueck', ['src/Verzeichnis.php', ' && $v->lesbar()', '']],
    ['Drosselung', 'routes/api.php', "Route::middleware('throttle:verbindungen')", 'Route::middleware([])', 'drosselt'],
    ['Signatur Rumpf', 'src/Http/Middleware/PrueftVerbindung.php', 'if (! $stimmt) {', 'if (false) {', 'Unterschrift ueber Rumpf'],
    ['Signatur Alter', 'src/Signatur.php', ' || abs(now()->getTimestamp() - (int) $zeit) > self::TOLERANZ', '', 'Unterschrift ueber Rumpf'],
    ['Signaturweg nimmt keinen Bearer', 'src/Http/Middleware/PrueftVerbindung.php', '$signiert ? $this->nachKennung($request) : $this->nachSchluessel($request)', '$this->nachSchluessel($request)', 'keinen blossen Schluessel', ['src/Http/Middleware/PrueftVerbindung.php', '        if ($signiert) {', '        if (false) {']],
    ['Dieb sperrt nicht aus', 'src/Ablauf/Pflege.php', "\$antwort = \$this->postbote->hole(\$v->gegenstelle_adresse, '/api/verbindungen/stand', \$schluessel);", "\$antwort = ['kennung' => \$v->kennung];", 'Schluesseldieb'],
    ['Erneuern: beide gelten', 'src/Http/Middleware/PrueftVerbindung.php', "->orWhere('eingang_hash_neu', \$hash)", '', 'beide Schluessel gelten'],
    ['Erneuern: verlorene Antwort', 'src/Ablauf/Pflege.php', '$e->getCode() >= 400 && $e->getCode() < 500', 'true', 'sperrt niemanden aus'],
    ['Erneuern: alter Schlüssel stirbt', 'src/Ablauf/Pflege.php', "                'eingang_hash' => \$v->eingang_hash_neu,\n", '', 'der alte gilt danach nicht mehr'],
    ['mehrdeutig', 'src/Verzeichnis.php', "return \$standard->count() === 1\n            ? \$standard->first()\n            : throw", "return true\n            ? (\$standard->first() ?? \$alle->first())\n            : throw", 'stumm eine zu nehmen'],
    ['keine halbe Verbindung', 'src/Ablauf/Verbinden.php', '            $v->delete();', '', 'keine halbe Verbindung'],
    ['Einheit der Verbindung (herein)', 'src/Http/Middleware/PrueftVerbindung.php', '$v->einheit_type !== $angemeldet->einheitTyp()', 'false', 'ueber eine Verbindung|Einheit auch auf einem signierten'],
    ['Einheit der Verbindung (hinaus)', 'src/Netz/Leitung.php', '$angemeldet !== null && $v->einheit_type !== $angemeldet->einheitTyp()', 'false', 'keinen Client fuer einen Weg einer anderen Einheit'],
    ['gewöhnliches 401 trennt nicht', 'src/Ablauf/Pflege.php', "\$status === 401 && \$stand === 'unbekannt'", '$status === 401', 'gewoehnliches 401'],
];

$original = [];
$zurueck = function () use (&$original, $wurzel): void {
    foreach ($original as $datei => $inhalt) {
        file_put_contents("{$wurzel}/{$datei}", $inhalt);
    }
    $original = [];
};
register_shutdown_function($zurueck);

$schlecht = 0;

foreach ($proben as $probe) {
    [$name, $datei, $suche, $ersatz, $test] = $probe;
    $aenderungen = [[$datei, $suche, $ersatz]];
    isset($probe[5]) && $aenderungen[] = $probe[5];
    $grund = null;

    foreach ($aenderungen as [$d, $s, $e]) {
        $inhalt = file_get_contents("{$wurzel}/{$d}");
        $original[$d] ??= $inhalt;

        if (substr_count($inhalt, $s) !== 1) {
            $grund = 'Stelle '.substr_count($inhalt, $s).'-mal gefunden in '.$d;
            break;
        }

        file_put_contents("{$wurzel}/{$d}", str_replace($s, $e, $inhalt));
        exec('php -l '.escapeshellarg("{$wurzel}/{$d}").' 2>&1', $aus, $code);
        $code !== 0 && $grund = 'Syntaxfehler in '.$d;
    }

    if ($grund === null) {
        $aus = [];
        exec('cd '.escapeshellarg($wurzel).' && vendor/bin/pest --colors=never --filter '.escapeshellarg($test).' 2>&1', $aus);
        $text = implode("\n", $aus);
        $grund = match (true) {
            str_contains($text, 'No tests found') => 'kein Test passt auf „'.$test.'“',
            ! preg_match('/Tests:\s+\d+ failed/', $text) => 'Test blieb GRÜN',
            default => null,
        };
    }

    $zurueck();
    echo ($grund === null ? 'rot, wie verlangt  ' : 'FEHLER             ').$name.($grund === null ? '' : ": {$grund}")."\n";
    $schlecht += $grund === null ? 0 : 1;
}

echo "\n".count($proben).' Gegenproben, '.$schlecht." schlecht\n";
exit($schlecht === 0 ? 0 : 1);
