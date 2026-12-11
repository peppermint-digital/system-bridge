<?php

namespace Peppermint\SystemBridge\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Peppermint\SystemBridge\Ablauf\Pflege;
use Peppermint\SystemBridge\Ablauf\Verbinden;
use Peppermint\SystemBridge\Adresse;
use Peppermint\SystemBridge\Einheiten\Einheit;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Stand;
use Peppermint\SystemBridge\Verzeichnis;
use Peppermint\SystemBridge\Weg;
use Peppermint\SystemBridge\Zugang;

/** Die Seite „Verbindungen“ und alles, was man dort klickt. */
class SeiteController
{
    /** Wo in der Sitzung steht, welche Anfragen DIESER Browser gestellt hat. */
    private const SITZUNG = 'verbindungen.anfragen';

    public function __construct(
        private readonly Verzeichnis $verzeichnis,
        private readonly Zugang $zugang,
        private readonly Adresse $adresse,
        private readonly Pflege $pflege,
    ) {}

    public function index(Request $request)
    {
        $liste = Verbindung::query()
            ->where('stand', '!=', Stand::Unbestaetigt)
            ->orderByRaw("case when stand = 'aktiv' then 0 else 1 end")
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Verbindung $v): bool => $this->darf($v));

        return Inertia::render(config('system-bridge.seiten.liste'), [
            'verbindungen' => $liste->map(fn (Verbindung $v): array => $this->zeile($v))->values()->all(),
            'ziele' => collect($this->adresse->bekannte())->map(fn (string $name, string $adresse): array => ['name' => $name, 'adresse' => $adresse])->values()->all(),
            'einheiten' => $this->einheiten(),
            'meldung' => $request->session()->get('verbindungen.meldung'),
        ]);
    }

    /** Schritt 1: „Verbinden“. */
    public function verbinden(Request $request, Verbinden $verbinden)
    {
        $daten = $request->validate([
            'adresse' => ['required', 'string', 'max:255'],
            'host' => ['nullable', 'string', 'max:255'],
            'einheit' => ['nullable', 'string', 'max:130'],
        ]);

        try {
            $adresse = Adresse::pruefe($daten['adresse']);
        } catch (VerbindungFehler $e) {
            throw $this->ungueltig('adresse', $e->getMessage());
        }

        if (! $this->adresse->istBekannt($adresse) && ($daten['host'] ?? null) !== Adresse::host($adresse)) {
            throw $this->ungueltig('host', 'Dieses System ist hier nicht bekannt. Tippe zur Bestätigung „'.Adresse::host($adresse).'“ ab.');
        }

        $einheit = $this->gewaehlteEinheit($daten['einheit'] ?? null);
        abort_unless($this->zugang->darf($einheit), 403);

        try {
            $start = $verbinden->beginne($adresse, $einheit);
        } catch (VerbindungFehler $e) {
            throw $this->ungueltig('adresse', $e->getMessage());
        }

        // Die letzten fünf genügen.
        $request->session()->put(self::SITZUNG, array_slice([...$request->session()->get(self::SITZUNG, []), $start['state']], -5));

        return Inertia::location($start['weiter']);
    }

    /** Schritt 5: zurück von der Gegenseite. */
    public function zurueck(Request $request, Verbinden $verbinden): RedirectResponse
    {
        $state = (string) $request->string('state');
        $eigene = $request->session()->get(self::SITZUNG, []);
        $anfrage = in_array($state, $eigene, true) ? $verbinden->zuState($state) : null;

        if ($anfrage === null) {
            return $this->zeige('fehler', 'Diese Rückkehr gehört zu keiner Anfrage von dir. Bitte neu verbinden.');
        }

        $request->session()->put(self::SITZUNG, array_values(array_diff($eigene, [$state])));

        // Sonst ließe sich die Antwort des einen Systems für die eines anderen ausgeben.
        if ($request->query('von') !== $anfrage->gegenstelle_adresse) {
            return $this->zeige('fehler', 'Die Antwort kam von einem anderen System als dem angefragten. Es wurde nichts verbunden.');
        }

        if (! $this->zugang->darf($this->verzeichnis->einheit($anfrage->einheit_type, $anfrage->einheit_id))) {
            abort(403);
        }

        if ($request->has('abgelehnt')) {
            $anfrage->verbrauche();

            return $this->zeige('hinweis', Adresse::host($anfrage->gegenstelle_adresse).' hat die Verbindung abgelehnt.');
        }

        try {
            $v = $verbinden->schliesseAb($anfrage, (string) $request->string('code'));
        } catch (VerbindungFehler $e) {
            return $this->zeige('fehler', 'Nicht verbunden: '.$e->getMessage());
        }

        return $this->zeige('erfolg', "Verbunden mit {$v->gegenstelle_name}.");
    }

    public function pruefen(int $id): RedirectResponse
    {
        return $this->versuche($id, function (Verbindung $v): string {
            $this->pflege->pruefe($v);

            return "{$v->gegenstelle_name} antwortet.";
        });
    }

    public function erneuern(int $id): RedirectResponse
    {
        return $this->versuche($id, function (Verbindung $v): string {
            $this->pflege->erneuere($v);

            return "{$v->gegenstelle_name} benutzt jetzt einen neuen Schlüssel.";
        });
    }

    public function standard(Request $request, int $id): RedirectResponse
    {
        $weg = $request->validate(['weg' => ['required', 'string', 'max:100']])['weg'];

        return $this->versuche($id, function (Verbindung $v) use ($weg): string {
            $this->pflege->setzeStandard($v, $weg);

            return "{$v->gegenstelle_name} ist jetzt der Standard.";
        });
    }

    public function trennen(int $id): RedirectResponse
    {
        $v = $this->finde($id);
        $aktiv = $v->stand === Stand::Aktiv;
        $gemeldet = $this->pflege->trenne($v);

        return ! $aktiv || $gemeldet
            ? $this->zeige('erfolg', "Getrennt von {$v->gegenstelle_name}.")
            : $this->zeige('hinweis', "Hier getrennt. {$v->gegenstelle_name} war nicht erreichbar und erfährt es beim nächsten Aufruf.");
    }

    /** @param  callable(Verbindung): string  $tat */
    private function versuche(int $id, callable $tat): RedirectResponse
    {
        $v = $this->finde($id);

        try {
            return $this->zeige('erfolg', $tat($v));
        } catch (VerbindungFehler $e) {
            return $this->zeige('fehler', $e->getMessage());
        }
    }

    private function finde(int $id): Verbindung
    {
        $v = Verbindung::query()->where('stand', '!=', Stand::Unbestaetigt)->findOrFail($id);
        abort_unless($this->darf($v), 403);

        return $v;
    }

    /** Gibt es die Einheit nicht mehr, braucht es das Recht für die ganze Installation. */
    private function darf(Verbindung $v): bool
    {
        return $this->zugang->darf($v->einheit());
    }

    private function gewaehlteEinheit(?string $schluessel): ?Einheit
    {
        if (! filled($schluessel)) {
            if (! in_array(null, $this->verzeichnis->einheitTypen(), true)) {
                throw $this->ungueltig('einheit', 'Bitte auswählen, was verbunden werden soll.');
            }

            return null;
        }

        [$typ, $id] = explode(':', $schluessel, 2) + [1 => ''];

        return $this->verzeichnis->einheit($typ, $id) ?? throw $this->ungueltig('einheit', 'Das gibt es hier nicht.');
    }

    /** @return list<array{wert: string, name: string}> */
    private function einheiten(): array
    {
        $liste = [];

        foreach ($this->verzeichnis->einheitTypen() as $typ) {
            if ($typ === null) {
                if ($this->zugang->darf(null)) {
                    $liste[] = ['wert' => '', 'name' => 'Ganzes System'];
                }

                continue;
            }

            foreach ($this->zugang->einheiten($typ) as $e) {
                $liste[] = ['wert' => $e->schluessel(), 'name' => $this->verzeichnis->quelle($typ)->bezeichnung().': '.$e->name];
            }
        }

        return $liste;
    }

    /** @return array<string, mixed> */
    private function zeile(Verbindung $v): array
    {
        $texte = fn (array $wege, array $namen): array => array_map(fn (string $n): string => $wege[$n]->text ?? $n, $namen);
        $genutzt = $this->verzeichnis->genutzte();

        return [
            'id' => $v->id,
            'name' => $v->gegenstelle_name,
            'adresse' => $v->gegenstelle_adresse,
            'gegenstelle_einheit' => $v->gegenstelle_einheit_name,
            'einheit' => $v->einheit()?->name,
            'einheit_wert' => $v->einheit_type === null ? '' : $v->einheit_type.':'.$v->einheit_id,
            'stand' => $v->stand->value,
            'hinweis' => match (true) {
                $v->stand !== Stand::Aktiv => null,
                $v->ruht() => 'Ruht: Diese Verbindung gehört zu '.$v->eigene_adresse.'.',
                ! $v->lesbar() => 'Der Schlüssel ist nicht mehr lesbar. Bitte neu verbinden.',
                default => null,
            },
            'ich_rufe' => $texte($genutzt, $v->ausgang()),
            'ich_erlaube' => $texte($this->verzeichnis->gebotene(), $v->eingang()),
            'standards' => array_values(array_map(
                fn (Weg $w): array => ['weg' => $w->name, 'text' => $w->text, 'ist' => in_array($w->name, $v->ist_standard_fuer ?? [], true)],
                array_filter($genutzt, fn (Weg $w): bool => $w->einzig && in_array($w->name, $v->ausgang(), true)),
            )),
            'ausgang_ok_am' => $v->ausgang_ok_am?->toIso8601String(),
            'eingang_am' => $v->eingang_am?->toIso8601String(),
            'letzter_fehler' => $v->letzter_fehler,
            'verbunden_von' => $v->verbunden_von,
        ];
    }

    private function zeige(string $art, string $text): RedirectResponse
    {
        return redirect()->route('verbindungen.index')->with('verbindungen.meldung', ['art' => $art, 'text' => $text]);
    }

    private function ungueltig(string $feld, string $text): ValidationException
    {
        return ValidationException::withMessages([$feld => $text])->redirectTo(route('verbindungen.index'));
    }
}
