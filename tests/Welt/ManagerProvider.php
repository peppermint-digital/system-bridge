<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Peppermint\SystemBridge\Facades\Verbindungen;

class ManagerProvider extends Grundlage
{
    public function boot(): void
    {
        parent::boot();
        config(['system-bridge.produkt' => 'manager', 'system-bridge.name' => 'Manager']);
        Verbindungen::bietet('shop.bestellungen', 'Bestellungen annehmen', einheit: LadenQuelle::class);
        Verbindungen::nutzt('shop.bestandsmeldung', 'Bestand an den Shop melden', einheit: LadenQuelle::class, signiert: true);
        Verbindungen::nutzt('sfp.uebergabe', 'Anbieter übergeben', einzig: true);
        $this->endpunkt('/api/shop/orders', 'shop.bestellungen');
    }
}
