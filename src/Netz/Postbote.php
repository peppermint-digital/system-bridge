<?php

namespace Peppermint\SystemBridge\Netz;

use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Peppermint\SystemBridge\Adresse;
use Peppermint\SystemBridge\Fehler\GegenseiteKenntUnsNicht;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Throwable;

/**
 * Die Aufrufe des Pakets selbst (`/api/verbindungen/*`). Vorsichtig, weil die
 * Gegenseite beim Verbinden noch fremd sein kann.
 */
class Postbote
{
    public const HOECHSTENS = 65536;

    /** Kopfzeile, mit der die Gegenseite sagt: Diese Verbindung gibt es hier nicht (mehr). */
    public const KENNT_NICHT = 'Verbindung-Stand';

    public function __construct(private readonly Namensaufloesung $namen) {}

    /** @return array<string, mixed> */
    public function hole(string $adresse, string $pfad, ?string $schluessel = null): array
    {
        return $this->lese($adresse, fn (PendingRequest $r) => $r->get($adresse.$pfad), $schluessel);
    }

    /**
     * @param  array<string, mixed>  $daten
     * @return array<string, mixed>
     */
    public function sende(string $adresse, string $pfad, array $daten, ?string $schluessel = null, int $sekunden = 5): array
    {
        return $this->lese($adresse, fn (PendingRequest $r) => $r->post($adresse.$pfad, $daten), $schluessel, $sekunden);
    }

    /**
     * @param  callable(PendingRequest): Response  $aufruf
     * @return array<string, mixed>
     */
    private function lese(string $adresse, callable $aufruf, ?string $schluessel, int $sekunden = 5): array
    {
        $host = Adresse::host($adresse);

        $request = Http::acceptJson()
            ->connectTimeout(3)
            ->timeout($sekunden)
            ->withoutRedirecting()
            ->withOptions(['sink' => new DroppingStream(Utils::streamFor(fopen('php://temp', 'w+')), self::HOECHSTENS)]);

        // Auf die geprüften IPs festnageln: Ein zweites Nachschlagen könnte
        // sonst eine andere, interne Adresse liefern.
        if (! app()->environment('local')) {
            $ips = array_map(fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $this->namen->oeffentliche($host));
            $request->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:443:".implode(',', $ips)]]]);
        }

        if ($schluessel !== null) {
            $request->withToken($schluessel);
        }

        try {
            $antwort = $aufruf($request);
        } catch (Throwable $e) {
            report_if(! $e instanceof ConnectionException, $e);

            throw new VerbindungFehler("{$host} ist nicht erreichbar.", 0, $e);
        }

        if ($antwort->status() === 401 && $antwort->header(self::KENNT_NICHT) === 'unbekannt') {
            throw new GegenseiteKenntUnsNicht("{$host} kennt diese Verbindung nicht mehr.", 401);
        }

        $daten = strlen($antwort->body()) > self::HOECHSTENS ? null : $antwort->json();

        if (! $antwort->successful() || ! is_array($daten)) {
            throw new VerbindungFehler("{$host} hat den Aufruf nicht angenommen (Antwort {$antwort->status()}).", $antwort->status());
        }

        return $daten;
    }
}
