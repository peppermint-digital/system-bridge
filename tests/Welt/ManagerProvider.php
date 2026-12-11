<?php

namespace Peppermint\Verbindungen\Tests\Welt;

use Peppermint\Verbindungen\Facades\Verbindungen;

class ManagerProvider extends Grundlage
{
    public function boot(): void
    {
        parent::boot();
        config(['verbindungen.produkt' => 'manager', 'verbindungen.name' => 'Manager']);
        Verbindungen::bietet('shop.bestellungen', 'Bestellungen annehmen', einheit: LadenQuelle::class);
        Verbindungen::nutzt('shop.bestandsmeldung', 'Bestand an den Shop melden', einheit: LadenQuelle::class, signiert: true);
        Verbindungen::nutzt('sfp.uebergabe', 'Anbieter übergeben', einzig: true);
        $this->endpunkt('/api/shop/orders', 'shop.bestellungen');
    }
}
