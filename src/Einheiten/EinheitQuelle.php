<?php

namespace Peppermint\Verbindungen\Einheiten;

/** Woher ein Produkt seine Einheiten nimmt. Wer darf, entscheidet das Gate, nicht die Quelle. */
interface EinheitQuelle
{
    /** Kurzer, dauerhafter Name, z. B. `shop`. Steht in der Datenbank. */
    public function typ(): string;

    /** Für Menschen, z. B. „Shop“. */
    public function bezeichnung(): string;

    /** @return iterable<Einheit> */
    public function alle(): iterable;

    public function finde(string $id): ?Einheit;

    /** Darf beim Zulassen eine neue Einheit entstehen? */
    public function kannAnlegen(): bool;

    /** Nur gerufen, wenn {@see kannAnlegen()} wahr ist. `$adresse` ist geprüft, der Rest kommt von der Gegenseite. */
    public function legeAn(string $name, ?string $kennung, string $adresse): Einheit;
}
