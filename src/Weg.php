<?php

namespace Peppermint\Verbindungen;

use Peppermint\Verbindungen\Einheiten\EinheitQuelle;

/** Ein angemeldeter Weg, aus Sicht dieses Produkts (bietet ODER nutzt). */
final readonly class Weg
{
    /** @param  class-string<EinheitQuelle>|null  $einheit */
    public function __construct(
        public string $name,
        public string $text,
        public ?string $einheit = null,
        public bool $einzig = false,
        public bool $signiert = false,
    ) {}

    public function quelle(): ?EinheitQuelle
    {
        return $this->einheit === null ? null : app($this->einheit);
    }

    public function einheitTyp(): ?string
    {
        return $this->quelle()?->typ();
    }

    /**
     * Was die Gegenseite über diesen Weg erfährt.
     *
     * @return array{weg: string, signiert: bool}
     */
    public function angabe(): array
    {
        return ['weg' => $this->name, 'signiert' => $this->signiert];
    }
}
