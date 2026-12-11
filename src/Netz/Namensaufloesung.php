<?php

namespace Peppermint\SystemBridge\Netz;

use Peppermint\SystemBridge\Fehler\VerbindungFehler;

/** Löst einen Namen auf und lässt nur öffentliche IPs durch, damit niemand uns ins eigene Netz schickt. */
class Namensaufloesung
{
    /** @return list<string> */
    public function oeffentliche(string $host): array
    {
        $ips = $this->ips($host);

        if ($ips === []) {
            throw new VerbindungFehler("{$host} ist nicht zu finden.");
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new VerbindungFehler("{$host} zeigt nicht auf eine öffentliche Adresse.");
            }
        }

        return $ips;
    }

    /** @return list<string> */
    protected function ips(string $host): array
    {
        $eintraege = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $e): ?string => $e['ip'] ?? $e['ipv6'] ?? null, $eintraege)));
    }
}
