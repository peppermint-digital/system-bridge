<?php

namespace Peppermint\SystemBridge\Ablauf;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Peppermint\SystemBridge\Ereignisse\VerbindungGetrennt;
use Peppermint\SystemBridge\Ereignisse\VerbindungHergestellt;
use Peppermint\SystemBridge\Fehler\GegenseiteKenntUnsNicht;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Geheim;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Netz\Postbote;
use Peppermint\SystemBridge\Stand;
use Peppermint\SystemBridge\Verzeichnis;

/** Alles, was mit einer bestehenden Verbindung geschieht. */
class Pflege
{
    public function __construct(private readonly Postbote $postbote, private readonly Verzeichnis $verzeichnis) {}

    /** Bestätigt: ersetzt eine frühere Verbindung desselben Paars und wählt Standards. */
    public function aktiviere(Verbindung $v): void
    {
        $ersetzt = DB::transaction(function () use ($v) {
            $frueher = Verbindung::query()
                ->whereKeyNot($v->getKey())
                ->where('stand', Stand::Aktiv)
                ->where('gegenstelle_adresse', $v->gegenstelle_adresse)
                ->where('gegenstelle_einheit', $v->gegenstelle_einheit)
                ->where('einheit_type', $v->einheit_type)
                ->where('einheit_id', $v->einheit_id)
                ->get();

            $standards = $frueher->flatMap(fn (Verbindung $alt): array => $alt->ist_standard_fuer ?? [])->all();
            $frueher->each->entwerte(Stand::Getrennt, 'Durch eine neue Verbindung ersetzt');

            foreach ($v->ausgang() as $weg) {
                $einzig = $this->verzeichnis->genutzte()[$weg]->einzig ?? false;

                if ($einzig && ! in_array($weg, $standards, true) && ! $this->hatStandard($v, $weg)) {
                    $standards[] = $weg;
                }
            }

            $v->forceFill([
                'stand' => Stand::Aktiv,
                'gueltig_bis' => null,
                'ist_standard_fuer' => array_values(array_intersect(array_unique($standards), $v->ausgang())),
            ])->save();

            return $frueher;
        });

        $ersetzt->each(fn (Verbindung $alt) => event(new VerbindungGetrennt($alt)));
        event(new VerbindungHergestellt($v));
    }

    /** Für diesen Weg ist ab jetzt DIESE Gegenstelle der Standard. */
    public function setzeStandard(Verbindung $v, string $weg): void
    {
        if ($v->stand !== Stand::Aktiv || ! in_array($weg, $v->ausgang(), true)) {
            throw new VerbindungFehler('Dieser Weg gehört nicht zu dieser Verbindung.');
        }

        DB::transaction(function () use ($v, $weg): void {
            foreach ($this->geschwister($v)->get() as $andere) {
                $andere->forceFill(['ist_standard_fuer' => array_values(array_diff($andere->ist_standard_fuer ?? [], [$weg]))])->save();
            }

            $v->forceFill(['ist_standard_fuer' => array_values(array_unique([...($v->ist_standard_fuer ?? []), $weg]))])->save();
        });
    }

    /** Ruft die Gegenseite und hält fest, was dabei herauskam. */
    public function pruefe(Verbindung $v): void
    {
        $this->mussBenutzbarSein($v);

        try {
            $antwort = $this->postbote->hole($v->gegenstelle_adresse, '/api/verbindungen/stand', $v->ausgang_schluessel);
        } catch (GegenseiteKenntUnsNicht $e) {
            $this->vonGegenseiteGetrennt($v);

            throw $e;
        } catch (VerbindungFehler $e) {
            $v->merkeFehler($e->getMessage());

            throw $e;
        }

        if (($antwort['kennung'] ?? null) !== $v->kennung) {
            $v->merkeFehler('Die Gegenseite antwortet mit einer anderen Verbindung.');

            throw new VerbindungFehler('Die Gegenseite antwortet mit einer anderen Verbindung.');
        }

        $this->klaereSchluessel($v, (string) ($antwort['ruft_mit'] ?? ''));
        $v->forceFill(['ausgang_ok_am' => now(), 'letzter_fehler' => null])->save();
    }

    /**
     * Neuer Schlüssel für die Aufrufe, die HIER ankommen, ohne Ausfall:
     * Beide gelten, bis die Gegenseite den neuen geprüft und übernommen hat.
     */
    public function erneuere(Verbindung $v): void
    {
        // Klärt nebenbei, welchen Schlüssel die Gegenseite gerade benutzt —
        // sonst überschriebe ein zweiter Versuch einen, der schon gilt.
        $this->pruefe($v);

        $neu = Geheim::neu();
        $geheimnis = $v->signatur_eingang !== null ? Geheim::neu() : null;
        $v->forceFill(['eingang_hash_neu' => Geheim::hash($neu), 'signatur_eingang_neu' => $geheimnis])->save();

        try {
            $this->postbote->sende($v->gegenstelle_adresse, '/api/verbindungen/erneuern', [
                'schluessel' => $neu,
                'geheimnis' => $geheimnis,
            ], $v->ausgang_schluessel, sekunden: 15);
        } catch (VerbindungFehler $e) {
            // Abgelehnt = sicher nicht übernommen. Ohne Antwort wissen wir es
            // nicht: Dann gelten weiter beide, und die nächste Prüfung klärt es.
            if ($e->getCode() >= 400 && $e->getCode() < 500) {
                $v->refresh()->forceFill(['eingang_hash_neu' => null, 'signatur_eingang_neu' => null])->save();
            }

            $v->merkeFehler('Schlüssel nicht erneuert: '.$e->getMessage());

            throw $e;
        }

        $this->klaereSchluessel($v->refresh(), Geheim::hash($neu));
        $v->merkeFehler(null);
    }

    /**
     * Empfänger-Seite des Erneuerns. Übernommen wird nur, was unter der
     * GESPEICHERTEN Adresse der Gegenseite wirklich gilt. Wer bloß unseren
     * Schlüssel erbeutet hat, kann damit weder umleiten noch aussperren.
     */
    public function uebernimm(Verbindung $v, string $schluessel, ?string $geheimnis): void
    {
        $antwort = $this->postbote->hole($v->gegenstelle_adresse, '/api/verbindungen/stand', $schluessel);

        if (($antwort['kennung'] ?? null) !== $v->kennung) {
            throw new VerbindungFehler('Der neue Schlüssel gehört nicht zu dieser Verbindung.');
        }

        // Nur ersetzen, wo es eins gibt: Sonst ließe sich eines unterschieben.
        $v->forceFill([
            'ausgang_schluessel' => $schluessel,
            'signatur_ausgang' => $v->signatur_ausgang !== null && $geheimnis !== null ? $geheimnis : $v->signatur_ausgang,
        ])->save();
    }

    /**
     * Hier sofort, dann Nachricht an die Gegenseite.
     *
     * @return bool ob die Gegenseite es erfahren hat
     */
    public function trenne(Verbindung $v): bool
    {
        try {
            $schluessel = $v->stand === Stand::Aktiv && ! $v->ruht() ? $v->ausgang_schluessel : null;
        } catch (DecryptException) {
            $schluessel = null;
        }

        $v->entwerte(Stand::Getrennt);
        event(new VerbindungGetrennt($v));

        if ($schluessel === null) {
            return false;
        }

        try {
            $this->postbote->sende($v->gegenstelle_adresse, '/api/verbindungen/trennen', [], $schluessel);

            return true;
        } catch (GegenseiteKenntUnsNicht) {
            return true;
        } catch (VerbindungFehler) {
            return false;
        }
    }

    public function vonGegenseiteGetrennt(Verbindung $v): void
    {
        $v->entwerte(Stand::GetrenntVonGegenseite);
        event(new VerbindungGetrennt($v));
    }

    /** Ergebnis eines echten Aufrufs festhalten. */
    public function bucheAntwort(Verbindung $v, int $status, string $stand): void
    {
        if ($status === 401 && $stand === 'unbekannt') {
            // Nur wenn die Zeile noch dieselbe ist: Zwischendurch kann neu
            // verbunden oder der Schlüssel erneuert worden sein.
            $jetzt = $v->fresh();

            if ($jetzt?->stand === Stand::Aktiv && $jetzt->getRawOriginal('ausgang_schluessel') === $v->getRawOriginal('ausgang_schluessel')) {
                $this->vonGegenseiteGetrennt($jetzt);
            }

            return;
        }

        if ($status >= 400) {
            $v->merkeFehler("Antwort {$status}");
        } elseif ($v->letzter_fehler !== null || $v->ausgang_ok_am === null || $v->ausgang_ok_am->lt(now()->subMinute())) {
            $v->forceFill(['ausgang_ok_am' => now(), 'letzter_fehler' => null])->save();
        }
    }

    /** `$ruftMit` = Hash des Schlüssels, den die Gegenseite gerade benutzt. */
    private function klaereSchluessel(Verbindung $v, string $ruftMit): void
    {
        if ($v->eingang_hash_neu === null) {
            return;
        }

        if (hash_equals($v->eingang_hash_neu, $ruftMit)) {
            $v->forceFill([
                'eingang_hash' => $v->eingang_hash_neu,
                'signatur_eingang' => $v->signatur_eingang_neu ?? $v->signatur_eingang,
                'eingang_hash_neu' => null,
                'signatur_eingang_neu' => null,
            ])->save();
        } elseif (hash_equals((string) $v->eingang_hash, $ruftMit)) {
            $v->forceFill(['eingang_hash_neu' => null, 'signatur_eingang_neu' => null])->save();
        }
    }

    private function mussBenutzbarSein(Verbindung $v): void
    {
        if ($v->stand !== Stand::Aktiv) {
            throw new VerbindungFehler('Diese Verbindung ist getrennt.');
        }

        if ($v->ruht()) {
            throw new VerbindungFehler('Diese Verbindung gehört zu '.$v->eigene_adresse.' und ruht hier.');
        }

        if (! $v->lesbar()) {
            throw new VerbindungFehler('Der Schlüssel ist nicht mehr lesbar. Bitte neu verbinden.');
        }
    }

    private function hatStandard(Verbindung $v, string $weg): bool
    {
        return $this->geschwister($v)->get()->contains(fn (Verbindung $a): bool => in_array($weg, $a->ist_standard_fuer ?? [], true));
    }

    /** @return Builder<Verbindung> */
    private function geschwister(Verbindung $v)
    {
        return Verbindung::query()
            ->whereKeyNot($v->getKey())
            ->where('stand', Stand::Aktiv)
            ->where('einheit_type', $v->einheit_type)
            ->where('einheit_id', $v->einheit_id);
    }
}
