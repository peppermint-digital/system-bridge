<?php

namespace Peppermint\SystemBridge;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Peppermint\SystemBridge\Einheiten\Einheit;
use Peppermint\SystemBridge\Einheiten\EinheitQuelle;
use Peppermint\SystemBridge\Fehler\MehrdeutigeVerbindung;
use Peppermint\SystemBridge\Modelle\Verbindung;

/** Welche Wege dieses Produkt bietet und nutzt — und welche Verbindung für einen Weg gilt. */
class Verzeichnis
{
    /** @var array<string, Weg> */
    private array $bietet = [];

    /** @var array<string, Weg> */
    private array $nutzt = [];

    public function __construct(private readonly Adresse $adresse) {}

    /** @param  class-string<EinheitQuelle>|null  $einheit */
    public function bietet(string $weg, string $text, ?string $einheit = null, bool $signiert = false): void
    {
        $this->bietet[$weg] = new Weg($weg, $text, $einheit, signiert: $signiert);
    }

    /** @param  class-string<EinheitQuelle>|null  $einheit */
    public function nutzt(string $weg, string $text, ?string $einheit = null, bool $einzig = false, bool $signiert = false): void
    {
        $this->nutzt[$weg] = new Weg($weg, $text, $einheit, $einzig, $signiert);
    }

    public function kenntAdresse(string $name, string $adresse): void
    {
        $this->adresse->kennt($name, $adresse);
    }

    /** @return array<string, Weg> */
    public function gebotene(): array
    {
        return $this->bietet;
    }

    /** @return array<string, Weg> */
    public function genutzte(): array
    {
        return $this->nutzt;
    }

    /** @return array<string, Weg> */
    public function gebotenFuer(?string $typ): array
    {
        return array_filter($this->bietet, fn (Weg $w): bool => $w->einheitTyp() === $typ);
    }

    /** @return array<string, Weg> */
    public function genutztFuer(?string $typ): array
    {
        return array_filter($this->nutzt, fn (Weg $w): bool => $w->einheitTyp() === $typ);
    }

    /** @return list<string|null> null = ganze Installation */
    public function einheitTypen(): array
    {
        return array_values(array_unique(array_map(
            fn (Weg $w): ?string => $w->einheitTyp(),
            [...array_values($this->bietet), ...array_values($this->nutzt)],
        ), SORT_REGULAR));
    }

    public function quelle(?string $typ): ?EinheitQuelle
    {
        foreach ([...array_values($this->bietet), ...array_values($this->nutzt)] as $weg) {
            if ($typ !== null && $weg->einheitTyp() === $typ) {
                return $weg->quelle();
            }
        }

        return null;
    }

    public function einheit(?string $typ, ?string $id): ?Einheit
    {
        return $id === null ? null : $this->quelle($typ)?->finde($id);
    }

    /**
     * Alle benutzbaren Verbindungen, über die ich diesen Weg rufen darf.
     *
     * @return Collection<int, Verbindung>
     */
    public function alle(string $weg, Model|string|int|null $einheit = null): Collection
    {
        $angemeldet = $this->nutzt[$weg] ?? throw new InvalidArgumentException("Der Weg „{$weg}“ ist nicht angemeldet (Verbindungen::nutzt).");
        $typ = $angemeldet->einheitTyp();

        // Ohne Einheit fragen, obwohl der Weg eine hat, wäre der Anfang einer
        // Verwechslung: Die Bestellung des einen Shops ginge unter dem anderen hinaus.
        if (($typ === null) !== ($einheit === null)) {
            throw new InvalidArgumentException($typ === null
                ? "Der Weg „{$weg}“ gilt für die ganze Installation, nicht je Einheit."
                : "Der Weg „{$weg}“ braucht eine Einheit ({$typ}).");
        }

        return Verbindung::query()
            ->where('stand', Stand::Aktiv)
            ->where('einheit_type', $typ)
            ->where('einheit_id', $einheit instanceof Model ? (string) $einheit->getKey() : ($einheit === null ? null : (string) $einheit))
            ->orderBy('id')
            ->get()
            ->filter(fn (Verbindung $v): bool => in_array($weg, $v->ausgang(), true) && ! $v->ruht() && $v->lesbar())
            ->values();
    }

    /**
     * Die eine Verbindung für diesen Weg, oder null.
     *
     * @throws MehrdeutigeVerbindung wenn mehrere in Frage kommen und keine Standard ist
     */
    public function fuer(string $weg, Model|string|int|null $einheit = null): ?Verbindung
    {
        $alle = $this->alle($weg, $einheit);

        if ($alle->count() <= 1) {
            return $alle->first();
        }

        $standard = $alle->filter(fn (Verbindung $v): bool => in_array($weg, $v->ist_standard_fuer ?? [], true));

        return $standard->count() === 1
            ? $standard->first()
            : throw new MehrdeutigeVerbindung("Für „{$weg}“ gibt es mehrere Verbindungen, und keine ist als Standard gewählt.");
    }
}
