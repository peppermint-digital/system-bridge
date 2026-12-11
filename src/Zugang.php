<?php

namespace Peppermint\Verbindungen;

use Illuminate\Support\Facades\Gate;
use Peppermint\Verbindungen\Einheiten\Einheit;

/** Wer darf? Das entscheidet das Produkt mit seinem Gate; hier wird nur gefragt. */
class Zugang
{
    public const RECHT = 'verbindungen.verwalten';

    public function __construct(private readonly Verzeichnis $verzeichnis) {}

    /** null = ganze Installation */
    public function darf(?Einheit $einheit): bool
    {
        return Gate::allows(self::RECHT, [$einheit?->modell]);
    }

    /** @return list<Einheit> */
    public function einheiten(string $typ): array
    {
        $alle = $this->verzeichnis->quelle($typ)?->alle() ?? [];

        return array_values(array_filter([...$alle], fn (Einheit $e): bool => $this->darf($e)));
    }

    /** Überhaupt etwas: die Installation oder wenigstens eine Einheit. */
    public function darfIrgendetwas(): bool
    {
        if ($this->darf(null)) {
            return true;
        }

        foreach ($this->verzeichnis->einheitTypen() as $typ) {
            if ($typ !== null && $this->einheiten($typ) !== []) {
                return true;
            }
        }

        return false;
    }
}
