<?php

namespace Peppermint\Verbindungen\Ablauf;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Peppermint\Verbindungen\Adresse;
use Peppermint\Verbindungen\Einheiten\Einheit;
use Peppermint\Verbindungen\Fehler\VerbindungFehler;
use Peppermint\Verbindungen\Geheim;
use Peppermint\Verbindungen\Modelle\Anfrage;
use Peppermint\Verbindungen\Modelle\Verbindung;
use Peppermint\Verbindungen\Netz\Postbote;
use Peppermint\Verbindungen\Person;
use Peppermint\Verbindungen\Stand;
use Peppermint\Verbindungen\Verzeichnis;
use Peppermint\Verbindungen\Weg;

/** Die Seite, die „Verbinden“ klickt (A). */
class Verbinden
{
    public const MINUTEN = 10;

    public function __construct(
        private readonly Verzeichnis $verzeichnis,
        private readonly Postbote $postbote,
        private readonly Pflege $pflege,
    ) {}

    /**
     * Schritt 1: Anfrage merken.
     *
     * @return array{kennung: string, state: string, weiter: string}
     */
    public function beginne(string $adresse, ?Einheit $einheit): array
    {
        $eigene = Adresse::eigene();

        if ($adresse === $eigene) {
            throw new VerbindungFehler('Ein System kann sich nicht mit sich selbst verbinden.');
        }

        Anfrage::raeumeAuf();

        $kennung = Geheim::neu();
        $state = Geheim::neu();
        $pruefwort = Geheim::neu();

        Anfrage::create([
            'richtung' => Anfrage::AUSGEHEND,
            'kennung_hash' => Geheim::hash($kennung),
            'state_hash' => Geheim::hash($state),
            'pkce_pruefwort' => $pruefwort,
            'pkce_summe' => Geheim::summe($pruefwort),
            'gegenstelle_adresse' => $adresse,
            'einheit_type' => $einheit?->typ,
            'einheit_id' => $einheit?->id,
            'wege' => [
                'bietet' => array_keys($this->verzeichnis->gebotenFuer($einheit?->typ)),
                'nutzt' => array_keys($this->verzeichnis->genutztFuer($einheit?->typ)),
            ],
            'person' => Person::schluessel(),
            'person_name' => Person::name(),
            'gueltig_bis' => now()->addMinutes(self::MINUTEN),
        ]);

        return [
            'kennung' => $kennung,
            'state' => $state,
            'weiter' => $adresse.'/verbindungen/zulassen?'.http_build_query(['von' => $eigene, 'anfrage' => $kennung, 'state' => $state]),
        ];
    }

    /**
     * Schritt 3: Die Gegenseite fragt nach, ob es die Anfrage wirklich gibt.
     *
     * @return array<string, mixed>|null
     */
    public function auskunft(string $kennung): ?array
    {
        $anfrage = Anfrage::query()
            ->where('richtung', Anfrage::AUSGEHEND)
            ->where('kennung_hash', Geheim::hash($kennung))
            ->first();

        if ($anfrage === null || ! $anfrage->offen()) {
            return null;
        }

        $einheit = $this->verzeichnis->einheit($anfrage->einheit_type, $anfrage->einheit_id);

        return [
            'an' => $anfrage->gegenstelle_adresse,
            'produkt' => Person::produkt(),
            'name' => Person::produktName(),
            'einheit' => $einheit === null ? null : [
                'id' => $einheit->schluessel(),
                'name' => Str::limit($einheit->name, 100, ''),
                'kennung' => $einheit->kennung,
            ],
            'pkce_summe' => $anfrage->pkce_summe,
            'bietet' => $this->angaben($this->verzeichnis->gebotene(), $anfrage->wege['bietet']),
            'nutzt' => $this->angaben($this->verzeichnis->genutzte(), $anfrage->wege['nutzt']),
        ];
    }

    /** Findet die Anfrage zu einer Rückkehr — nur für dieselbe Person. */
    public function zuState(string $state): ?Anfrage
    {
        return Anfrage::query()
            ->where('richtung', Anfrage::AUSGEHEND)
            ->where('state_hash', Geheim::hash($state))
            ->where('person', Person::schluessel())
            ->first();
    }

    /** Schritte 6 und 7: Code einlösen, Schlüssel tauschen, gegenprüfen. */
    public function schliesseAb(Anfrage $anfrage, string $code): Verbindung
    {
        if (! $anfrage->verbrauche()) {
            throw new VerbindungFehler('Die Anfrage ist abgelaufen oder schon benutzt. Bitte neu verbinden.');
        }

        // Die Adresse kommt aus der EIGENEN Anfrage, nie aus der Rückkehr.
        $an = $anfrage->gegenstelle_adresse;
        $schluessel = Geheim::neu();
        $geheimnis = $this->brauchtSignatur($this->verzeichnis->gebotene(), $anfrage->wege['bietet']) ? Geheim::neu() : null;

        $antwort = $this->gepruefteAntwort($this->postbote->sende($an, '/api/verbindungen/einloesen', [
            'code' => $code,
            'pruefwort' => $anfrage->pkce_pruefwort,
            'von' => Adresse::eigene(),
            'schluessel' => $schluessel,
            'geheimnis' => $geheimnis,
        ]));

        // Nie mehr, als ich selbst angefragt habe.
        $wege = [
            'eingang' => array_values(array_intersect($anfrage->wege['bietet'], $antwort['ruft'])),
            'ausgang' => array_values(array_intersect($anfrage->wege['nutzt'], $antwort['wird_gerufen'])),
        ];

        $v = Verbindung::create([
            'kennung' => $antwort['kennung'],
            'einheit_type' => $anfrage->einheit_type,
            'einheit_id' => $anfrage->einheit_id,
            'gegenstelle_produkt' => $antwort['produkt'],
            'gegenstelle_name' => $antwort['name'],
            'gegenstelle_adresse' => $an,
            'gegenstelle_einheit' => $antwort['einheit']['id'] ?? null,
            'gegenstelle_einheit_name' => $antwort['einheit']['name'] ?? null,
            'eigene_adresse' => Adresse::eigene(),
            'wege' => $wege,
            'eingang_hash' => Geheim::hash($schluessel),
            'ausgang_schluessel' => $antwort['schluessel'],
            'signatur_eingang' => $this->brauchtSignatur($this->verzeichnis->gebotene(), $wege['eingang']) ? $geheimnis : null,
            'signatur_ausgang' => $antwort['geheimnis'] ?? null,
            'stand' => Stand::Unbestaetigt,
            'gueltig_bis' => now()->addMinutes(self::MINUTEN),
            'verbunden_von' => $anfrage->person_name,
        ]);

        try {
            $stand = $this->postbote->hole($an, '/api/verbindungen/stand', $v->ausgang_schluessel);

            if (($stand['kennung'] ?? null) !== $v->kennung) {
                throw new VerbindungFehler('Die Gegenseite antwortet mit einer anderen Verbindung.');
            }
        } catch (VerbindungFehler $e) {
            // Nichts Halbes stehen lassen; die Gegenseite verfällt sonst von selbst.
            try {
                $this->postbote->sende($an, '/api/verbindungen/trennen', [], $v->ausgang_schluessel);
            } catch (VerbindungFehler) {
            }

            $v->delete();

            throw $e;
        }

        $v->forceFill(['ausgang_ok_am' => now()]);
        $this->pflege->aktiviere($v);

        return $v;
    }

    /**
     * @param  array<string, mixed>  $antwort
     * @return array<string, mixed>
     */
    private function gepruefteAntwort(array $antwort): array
    {
        $pruefung = Validator::make($antwort, [
            'kennung' => ['required', 'uuid', 'unique:verbindungen,kennung'],
            'produkt' => ['required', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:120'],
            'einheit' => ['nullable', 'array'],
            'einheit.id' => ['required_with:einheit', 'string', 'max:130'],
            'einheit.name' => ['required_with:einheit', 'string', 'max:120'],
            'schluessel' => ['required', 'string', 'min:32', 'max:200'],
            'geheimnis' => ['nullable', 'string', 'min:32', 'max:200'],
            'ruft' => ['present', 'array'],
            'ruft.*' => ['string'],
            'wird_gerufen' => ['present', 'array'],
            'wird_gerufen.*' => ['string'],
        ]);

        if ($pruefung->fails()) {
            throw new VerbindungFehler('Die Gegenseite hat unverständlich geantwortet.');
        }

        return $antwort;
    }

    /**
     * @param  array<string, Weg>  $wege
     * @param  list<string>  $namen
     * @return list<array{weg: string, signiert: bool}>
     */
    private function angaben(array $wege, array $namen): array
    {
        return array_values(array_map(
            fn (Weg $w): array => $w->angabe(),
            array_intersect_key($wege, array_flip($namen)),
        ));
    }

    /**
     * @param  array<string, Weg>  $wege
     * @param  list<string>  $namen
     */
    private function brauchtSignatur(array $wege, array $namen): bool
    {
        return array_filter(array_intersect_key($wege, array_flip($namen)), fn (Weg $w): bool => $w->signiert) !== [];
    }
}
