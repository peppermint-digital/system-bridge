<?php

namespace Peppermint\SystemBridge\Ablauf;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Peppermint\SystemBridge\Adresse;
use Peppermint\SystemBridge\Einheiten\Einheit;
use Peppermint\SystemBridge\Ereignisse\VerbindungGetrennt;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Geheim;
use Peppermint\SystemBridge\Modelle\Anfrage;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Netz\Postbote;
use Peppermint\SystemBridge\Person;
use Peppermint\SystemBridge\Stand;
use Peppermint\SystemBridge\Verzeichnis;
use Peppermint\SystemBridge\Weg;

/** Die Seite, die „Zulassen“ klickt (B). */
class Zulassen
{
    /** So lange gilt ein Einmal-Code, in Sekunden. */
    public const CODE_GILT = 60;

    /** Zuordnung „neu anlegen“. */
    public const NEU = 'neu';

    public function __construct(
        private readonly Verzeichnis $verzeichnis,
        private readonly Postbote $postbote,
        private readonly Pflege $pflege,
    ) {}

    /**
     * Schritt 3: holt die Anfrage bei der Gegenseite und rechnet aus, was davon hier möglich ist.
     *
     * @return array{von: string, pkce_summe: string, gegenstelle: array<string, string|null>, eingang: list<string>, ausgang: list<string>, typ: string|null}
     */
    public function hole(string $von, string $kennung): array
    {
        $a = $this->postbote->hole($von, '/api/verbindungen/anfragen/'.rawurlencode($kennung));

        $pruefung = Validator::make($a, [
            'an' => ['required', 'string'],
            'produkt' => ['required', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:120'],
            'einheit' => ['nullable', 'array'],
            'einheit.id' => ['required_with:einheit', 'string', 'max:130'],
            'einheit.name' => ['required_with:einheit', 'string', 'max:120'],
            'einheit.kennung' => ['nullable', 'string', 'max:120'],
            'pkce_summe' => ['required', 'string', 'size:43'],
            'bietet' => ['present', 'array', 'max:50'],
            'bietet.*.weg' => ['required', 'string'],
            'bietet.*.signiert' => ['required', 'boolean'],
            'nutzt' => ['present', 'array', 'max:50'],
            'nutzt.*.weg' => ['required', 'string'],
            'nutzt.*.signiert' => ['required', 'boolean'],
        ]);

        if ($pruefung->fails()) {
            throw new VerbindungFehler('Die Gegenseite hat unverständlich geantwortet.');
        }

        // Die Anfrage muss für UNS gestellt sein, sonst reicht jemand eine weiter.
        if ($a['an'] !== Adresse::eigene()) {
            throw new VerbindungFehler('Diese Anfrage war für ein anderes System bestimmt.');
        }

        $eingang = $this->schnitt($this->verzeichnis->gebotene(), $a['nutzt']);
        $ausgang = $this->schnitt($this->verzeichnis->genutzte(), $a['bietet']);
        $typen = array_values(array_unique(array_map(fn (Weg $w): ?string => $w->einheitTyp(), [...$eingang, ...$ausgang]), SORT_REGULAR));

        if ($typen === []) {
            throw new VerbindungFehler('Diese beiden Systeme haben nichts, was sie verbinden könnten.');
        }

        if (count($typen) > 1) {
            throw new VerbindungFehler('Die gewünschten Wege gehören hier zu verschiedenen Dingen und lassen sich nicht zusammen verbinden.');
        }

        return [
            'von' => $von,
            'pkce_summe' => $a['pkce_summe'],
            'gegenstelle' => [
                'produkt' => $a['produkt'],
                'name' => $a['name'],
                'einheit' => $a['einheit']['id'] ?? null,
                'einheit_name' => $a['einheit']['name'] ?? null,
                'einheit_kennung' => $a['einheit']['kennung'] ?? null,
            ],
            'eingang' => array_map(fn (Weg $w): string => $w->name, $eingang),
            'ausgang' => array_map(fn (Weg $w): string => $w->name, $ausgang),
            'typ' => $typen[0],
        ];
    }

    /**
     * Schritt 4: zugestimmt. Gibt den Einmal-Code zurück; gespeichert wird nur sein Hash.
     *
     * @param  array<string, mixed>  $vorgang  aus {@see hole()}, genau das, was der Admin gesehen hat
     */
    public function erlaube(array $vorgang, string $kennung, ?string $einheitId): string
    {
        Anfrage::raeumeAuf();
        $code = Geheim::neu();

        Anfrage::create([
            'richtung' => Anfrage::EINGEHEND,
            'kennung_hash' => Geheim::hash($kennung),
            'code_hash' => Geheim::hash($code),
            'pkce_summe' => $vorgang['pkce_summe'],
            'gegenstelle_adresse' => $vorgang['von'],
            'gegenstelle' => $vorgang['gegenstelle'],
            'einheit_type' => $vorgang['typ'],
            'einheit_id' => $einheitId,
            'wege' => ['eingang' => $vorgang['eingang'], 'ausgang' => $vorgang['ausgang']],
            'person' => Person::schluessel(),
            'person_name' => Person::name(),
            'gueltig_bis' => now()->addSeconds(self::CODE_GILT),
        ]);

        return $code;
    }

    /**
     * Schritt 6. Jeder Grund abzulehnen gibt dieselbe Antwort (null).
     *
     * @param  array{code: string, pruefwort: string, von: string, schluessel: string, geheimnis?: string|null}  $daten
     * @return array<string, mixed>|null
     */
    public function loeseEin(array $daten): ?array
    {
        $anfrage = Anfrage::query()
            ->where('richtung', Anfrage::EINGEHEND)
            ->where('code_hash', Geheim::hash($daten['code']))
            ->first();

        if ($anfrage === null) {
            return null;
        }

        if ($anfrage->benutzt_am !== null) {
            $this->sperre($anfrage);

            return null;
        }

        if (! hash_equals($anfrage->gegenstelle_adresse, $daten['von'])
            || ! hash_equals($anfrage->pkce_summe, Geheim::summe($daten['pruefwort']))) {
            return null;
        }

        $antwort = DB::transaction(fn (): ?array => $anfrage->verbrauche() ? $this->lege($anfrage, $daten) : null);

        if ($antwort === null && $anfrage->refresh()->benutzt_am !== null) {
            $this->sperre($anfrage);
        }

        return $antwort;
    }

    /**
     * @param  array<string, mixed>  $daten
     * @return array<string, mixed>
     */
    private function lege(Anfrage $anfrage, array $daten): array
    {
        $g = $anfrage->gegenstelle;
        $einheit = $anfrage->einheit_id === self::NEU
            ? $this->verzeichnis->quelle($anfrage->einheit_type)->legeAn($g['einheit_name'] ?? $g['name'], $g['einheit_kennung'], $anfrage->gegenstelle_adresse)
            : $this->verzeichnis->einheit($anfrage->einheit_type, $anfrage->einheit_id);

        $signiert = fn (array $wege, array $namen): bool => array_filter(
            array_intersect_key($wege, array_flip($namen)),
            fn (Weg $w): bool => $w->signiert,
        ) !== [];

        $schluessel = Geheim::neu();
        $geheimnis = $signiert($this->verzeichnis->gebotene(), $anfrage->wege['eingang']) ? Geheim::neu() : null;

        $v = Verbindung::create([
            'kennung' => (string) Str::uuid(),
            'einheit_type' => $anfrage->einheit_type,
            'einheit_id' => $einheit?->id ?? $anfrage->einheit_id,
            'gegenstelle_produkt' => $g['produkt'],
            'gegenstelle_name' => $g['name'],
            'gegenstelle_adresse' => $anfrage->gegenstelle_adresse,
            'gegenstelle_einheit' => $g['einheit'],
            'gegenstelle_einheit_name' => $g['einheit_name'],
            'eigene_adresse' => Adresse::eigene(),
            'wege' => $anfrage->wege,
            'eingang_hash' => Geheim::hash($schluessel),
            'ausgang_schluessel' => $daten['schluessel'],
            'signatur_eingang' => $geheimnis,
            'signatur_ausgang' => $signiert($this->verzeichnis->genutzte(), $anfrage->wege['ausgang']) ? ($daten['geheimnis'] ?? null) : null,
            'stand' => Stand::Unbestaetigt,
            'gueltig_bis' => now()->addMinutes(Verbinden::MINUTEN),
            'verbunden_von' => $anfrage->person_name,
        ]);

        $anfrage->forceFill(['verbindung_id' => $v->id])->save();

        return [
            'kennung' => $v->kennung,
            'produkt' => Person::produkt(),
            'name' => Person::produktName(),
            'einheit' => $einheit === null ? null : ['id' => $einheit->schluessel(), 'name' => Str::limit($einheit->name, 100, '')],
            'schluessel' => $schluessel,
            'geheimnis' => $geheimnis,
            // Aus MEINER Sicht: worauf ich gerufen werde, worauf ich rufe.
            'wird_gerufen' => $anfrage->wege['eingang'],
            'ruft' => $anfrage->wege['ausgang'],
        ];
    }

    /** Ein zweimal vorgelegter Code ist ein gestohlener Code. */
    private function sperre(Anfrage $anfrage): void
    {
        $v = Verbindung::query()->find($anfrage->verbindung_id);

        if ($v !== null && in_array($v->stand, [Stand::Unbestaetigt, Stand::Aktiv], true)) {
            $v->entwerte(Stand::Getrennt, 'Gesperrt: Der Einmal-Code wurde zweimal vorgelegt');
            event(new VerbindungGetrennt($v));
        }
    }

    /**
     * @param  array<string, Weg>  $meine
     * @param  list<array{weg: string, signiert: bool}>  $ihre
     * @return list<Weg>
     */
    private function schnitt(array $meine, array $ihre): array
    {
        $treffer = [];

        foreach ($ihre as $i) {
            $weg = $meine[$i['weg']] ?? null;

            if ($weg !== null && $weg->signiert === $i['signiert']) {
                $treffer[$weg->name] = $weg;
            }
        }

        return array_values($treffer);
    }

    /**
     * Welche Einheit hier passt am ehesten? Gleiches Kürzel.
     *
     * @param  list<Einheit>  $auswahl
     */
    public function vorschlag(array $auswahl, ?string $kennung): ?string
    {
        foreach ($auswahl as $e) {
            if ($kennung !== null && $e->kennung === $kennung) {
                return $e->id;
            }
        }

        return null;
    }
}
