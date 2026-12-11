<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Peppermint\SystemBridge\Facades\Verbindungen;

class ShopProvider extends Grundlage
{
    public function boot(): void
    {
        parent::boot();
        config(['system-bridge.produkt' => 'shop', 'system-bridge.name' => 'Crewtex-Shop']);
        Verbindungen::nutzt('shop.bestellungen', 'Bestellungen übergeben', einheit: LadenQuelle::class, einzig: true);
        Verbindungen::bietet('shop.bestandsmeldung', 'Bestand melden', einheit: LadenQuelle::class, signiert: true);
        $this->endpunkt('/api/verwaltung/stock', 'shop.bestandsmeldung');
    }
}
