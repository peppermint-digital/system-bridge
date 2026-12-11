<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Peppermint\SystemBridge\Facades\Verbindungen;

class SfpProvider extends Grundlage
{
    public function boot(): void
    {
        parent::boot();
        config(['system-bridge.produkt' => 'sfp', 'system-bridge.name' => 'Schülerferienpass']);
        Verbindungen::bietet('sfp.uebergabe', 'Anbieter anlegen');
        $this->endpunkt('/api/partner', 'sfp.uebergabe');
    }
}
