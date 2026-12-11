<?php

namespace Peppermint\SystemBridge\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Peppermint\SystemBridge\Ablauf\Zulassen;
use Peppermint\SystemBridge\Adresse;
use Peppermint\SystemBridge\Einheiten\Einheit;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Geheim;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Stand;
use Peppermint\SystemBridge\Verzeichnis;
use Peppermint\SystemBridge\Weg;
use Peppermint\SystemBridge\Zugang;
use Symfony\Component\HttpFoundation\Response;

/** Die Seite „Möchtest du das zulassen?“. */
class ZulassenController
{
    public function __construct(
        private readonly Zulassen $zulassen,
        private readonly Verzeichnis $verzeichnis,
        private readonly Zugang $zugang,
        private readonly Adresse $adresse,
    ) {}

    /** Schritte 2 und 3. */
    public function zeige(Request $request)
    {
        try {
            [$von, $kennung, $state] = $this->link($request);

            if (! $this->adresse->istBekannt($von) && ! $request->session()->get($this->merker($von, $kennung))) {
                return $this->seite('unbekannt', ['host' => Adresse::host($von), 'link' => ['von' => $von, 'anfrage' => $kennung, 'state' => $state]]);
            }

            $vorgang = $this->zulassen->hole($von, $kennung);
        } catch (VerbindungFehler $e) {
            return $this->seite('fehler', ['text' => $e->getMessage()]);
        }

        $auswahl = $vorgang['typ'] === null ? [] : $this->zugang->einheiten($vorgang['typ']);
        $quelle = $this->verzeichnis->quelle($vorgang['typ']);
        $neu = $quelle !== null && $quelle->kannAnlegen() && $this->zugang->darf(null);

        if ($vorgang['typ'] === null ? ! $this->zugang->darf(null) : ($auswahl === [] && ! $neu)) {
            return $this->seite('fehler', ['text' => 'Dir fehlt hier das Recht, das zuzulassen.']);
        }

        // Was der Admin jetzt sieht, ist das, dem er zustimmt. Es bleibt in der
        // Sitzung und wird nicht noch einmal geholt.
        $id = Geheim::neu();
        $request->session()->put('verbindungen.vorgang', ['id' => $id, 'kennung' => $kennung, 'state' => $state, 'daten' => $vorgang]);

        $verbunden = Verbindung::query()->where('stand', Stand::Aktiv)->where('einheit_type', $vorgang['typ'])->pluck('gegenstelle_name', 'einheit_id');
        $vorschlag = $this->zulassen->vorschlag($auswahl, $vorgang['gegenstelle']['einheit_kennung']);

        return $this->seite('frage', [
            'vorgang' => $id,
            'name' => $vorgang['gegenstelle']['name'],
            'host' => Adresse::host($von),
            'gegenstelle_einheit' => $vorgang['gegenstelle']['einheit_name'],
            // Immer die EIGENEN Worte für einen Weg, nie die der Gegenseite.
            'darf' => $this->texte($this->verzeichnis->gebotene(), $vorgang['eingang']),
            'im_gegenzug' => $this->texte($this->verzeichnis->genutzte(), $vorgang['ausgang']),
            'zuordnen' => $vorgang['typ'] === null ? null : [
                'bezeichnung' => $quelle->bezeichnung(),
                'auswahl' => array_map(fn (Einheit $e): array => ['id' => $e->id, 'name' => $e->name, 'verbunden_mit' => $verbunden[$e->id] ?? null], $auswahl),
                'neu' => $neu,
                'vorschlag' => $vorschlag ?? ($neu ? Zulassen::NEU : null),
            ],
        ]);
    }

    /** Unbekannte Adresse: Der Admin tippt den Namen ab, vorher wird dort nichts abgerufen. */
    public function bestaetigen(Request $request)
    {
        try {
            [$von, $kennung, $state] = $this->link($request);
        } catch (VerbindungFehler $e) {
            return $this->seite('fehler', ['text' => $e->getMessage()]);
        }

        $zurueck = route('verbindungen.zulassen', ['von' => $von, 'anfrage' => $kennung, 'state' => $state]);

        if (trim((string) $request->string('host')) !== Adresse::host($von)) {
            throw ValidationException::withMessages(['host' => 'Das stimmt nicht überein.'])->redirectTo($zurueck);
        }

        $request->session()->put($this->merker($von, $kennung), true);

        return redirect()->to($zurueck);
    }

    /** Schritt 4: „Zulassen“. */
    public function erlaube(Request $request): Response
    {
        $v = $this->vorgang($request);
        $typ = $v['daten']['typ'];
        $wahl = null;

        if ($typ !== null) {
            $wahl = $request->validate(['einheit' => ['required', 'string', 'max:64']])['einheit'];
        }

        if ($wahl === Zulassen::NEU) {
            abort_unless($this->verzeichnis->quelle($typ)->kannAnlegen() && $this->zugang->darf(null), 403);
        } else {
            $einheit = $this->verzeichnis->einheit($typ, $wahl);
            abort_if($typ !== null && $einheit === null, 404);
            abort_unless($this->zugang->darf($einheit), 403);
        }

        $request->session()->forget('verbindungen.vorgang');

        return $this->zurueckZu($v, ['code' => $this->zulassen->erlaube($v['daten'], $v['kennung'], $wahl)]);
    }

    public function lehneAb(Request $request): Response
    {
        $v = $this->vorgang($request);
        $request->session()->forget('verbindungen.vorgang');

        return $this->zurueckZu($v, ['abgelehnt' => 1]);
    }

    /** @return array{string, string, string} */
    private function link(Request $request): array
    {
        $kennung = (string) $request->string('anfrage');
        $state = (string) $request->string('state');
        $von = Adresse::pruefe((string) $request->string('von'));

        if (! preg_match('/^[\w-]{20,100}$/', $kennung) || ! preg_match('/^[\w-]{20,100}$/', $state)) {
            throw new VerbindungFehler('Der Link ist unvollständig.');
        }

        if ($von === Adresse::eigene()) {
            throw new VerbindungFehler('Ein System kann sich nicht mit sich selbst verbinden.');
        }

        return [$von, $kennung, $state];
    }

    /** @return array{id: string, kennung: string, state: string, daten: array<string, mixed>} */
    private function vorgang(Request $request): array
    {
        $v = $request->session()->get('verbindungen.vorgang');
        abort_unless(is_array($v) && hash_equals($v['id'], (string) $request->string('vorgang')), 419);

        return $v;
    }

    /**
     * Der Pfad ist fest, übergeben wird nur die Herkunft.
     *
     * @param  array<string, mixed>  $v
     * @param  array<string, string|int>  $mit
     */
    private function zurueckZu(array $v, array $mit): Response
    {
        return Inertia::location($v['daten']['von'].'/verbindungen/zurueck?'.http_build_query([...$mit, 'state' => $v['state'], 'von' => Adresse::eigene()]));
    }

    /** Das Abtippen gilt nur für genau diesen Vorgang. */
    private function merker(string $von, string $kennung): string
    {
        return 'verbindungen.abgetippt.'.Geheim::hash($von.'|'.$kennung);
    }

    /**
     * @param  array<string, Weg>  $wege
     * @param  list<string>  $namen
     * @return list<string>
     */
    private function texte(array $wege, array $namen): array
    {
        return array_map(fn (string $n): string => $wege[$n]->text, $namen);
    }

    /** @param  array<string, mixed>  $daten */
    private function seite(string $schritt, array $daten)
    {
        return Inertia::render(config('system-bridge.seiten.zulassen'), ['schritt' => $schritt, ...$daten]);
    }
}
