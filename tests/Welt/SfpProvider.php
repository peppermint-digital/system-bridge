<?php

namespace Peppermint\Verbindungen\Tests\Welt;

use Peppermint\Verbindungen\Facades\Verbindungen;

class SfpProvider extends Grundlage
{
    public function boot(): void
    {
        parent::boot();
        config(['verbindungen.produkt' => 'sfp', 'verbindungen.name' => 'Schülerferienpass']);
        Verbindungen::bietet('sfp.uebergabe', 'Anbieter anlegen');
        $this->endpunkt('/api/partner', 'sfp.uebergabe');
    }
}
