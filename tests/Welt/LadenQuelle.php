<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Peppermint\SystemBridge\Einheiten\Einheit;
use Peppermint\SystemBridge\Einheiten\EinheitQuelle;

class LadenQuelle implements EinheitQuelle
{
    public function typ(): string
    {
        return 'shop';
    }

    public function bezeichnung(): string
    {
        return 'Shop';
    }

    public function alle(): iterable
    {
        return Laden::query()->orderBy('id')->get()->map($this->einheit(...));
    }

    public function finde(string $id): ?Einheit
    {
        $l = Laden::find($id);

        return $l === null ? null : $this->einheit($l);
    }

    public function kannAnlegen(): bool
    {
        return (bool) config('test.kann_anlegen', false);
    }

    public function legeAn(string $name, ?string $kennung, string $adresse): Einheit
    {
        return $this->einheit(Laden::create(['name' => $name, 'slug' => $kennung, 'adresse' => $adresse]));
    }

    private function einheit(Laden $l): Einheit
    {
        return new Einheit($this->typ(), (string) $l->id, $l->name, $l->slug, $l);
    }
}
