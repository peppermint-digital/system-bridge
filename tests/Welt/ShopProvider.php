<?php

namespace Peppermint\Verbindungen\Tests\Welt;

use Peppermint\Verbindungen\Facades\Verbindungen;

class ShopProvider extends Grundlage
{
    public function boot(): void
    {
        parent::boot();
        config(['verbindungen.produkt' => 'shop', 'verbindungen.name' => 'Crewtex-Shop']);
        Verbindungen::nutzt('shop.bestellungen', 'Bestellungen übergeben', einheit: LadenQuelle::class, einzig: true);
        Verbindungen::bietet('shop.bestandsmeldung', 'Bestand melden', einheit: LadenQuelle::class, signiert: true);
        $this->endpunkt('/api/verwaltung/stock', 'shop.bestandsmeldung');
    }
}
