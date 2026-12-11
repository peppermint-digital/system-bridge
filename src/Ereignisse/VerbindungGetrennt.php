<?php

namespace Peppermint\SystemBridge\Ereignisse;

use Peppermint\SystemBridge\Modelle\Verbindung;

/** Hier oder von der Gegenseite getrennt, oder durch eine neue Verbindung ersetzt. */
final readonly class VerbindungGetrennt
{
    public function __construct(public Verbindung $verbindung) {}
}
