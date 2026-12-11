<?php

namespace Peppermint\Verbindungen\Ereignisse;

use Peppermint\Verbindungen\Modelle\Verbindung;

/** Beide Seiten haben sich bestätigt. Hier leert ein Produkt z. B. Zwischenspeicher. */
final readonly class VerbindungHergestellt
{
    public function __construct(public Verbindung $verbindung) {}
}
