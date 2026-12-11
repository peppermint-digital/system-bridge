<?php

namespace Peppermint\Verbindungen\Einheiten;

use Illuminate\Database\Eloquent\Model;

/** Das, was verbunden wird, z. B. ein einzelner Shop. */
final readonly class Einheit
{
    public function __construct(
        public string $typ,
        public string $id,
        public string $name,
        /** Kürzel, für den Vorschlag beim Zuordnen. */
        public ?string $kennung = null,
        /** Geht an das Gate `verbindungen.verwalten`. */
        public ?Model $modell = null,
    ) {}

    /** Eindeutig innerhalb einer Installation. */
    public function schluessel(): string
    {
        return $this->typ.':'.$this->id;
    }
}
