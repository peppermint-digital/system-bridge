<?php

namespace Peppermint\Verbindungen\Tests\Welt;

use Peppermint\Verbindungen\Netz\Namensaufloesung;

final class FesteNamen extends Namensaufloesung
{
    /** @var array<string, list<string>> */
    public static array $ips = [];

    protected function ips(string $host): array
    {
        return self::$ips[$host] ?? ['93.184.216.34'];
    }
}
