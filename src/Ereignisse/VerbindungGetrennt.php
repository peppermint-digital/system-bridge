<?php

namespace Peppermint\Verbindungen\Ereignisse;

use Peppermint\Verbindungen\Modelle\Verbindung;

/** Hier oder von der Gegenseite getrennt, oder durch eine neue Verbindung ersetzt. */
final readonly class VerbindungGetrennt
{
    public function __construct(public Verbindung $verbindung) {}
}
