<?php

namespace Peppermint\SystemBridge;

use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Modelle\Verbindung;

/** Herkunft eines Systems: `https://host`, sonst nichts. Der Pfad steht immer im Paket. */
final class Adresse
{
    /** @var list<array{name: string, adresse: string}> */
    private array $zusaetzlich = [];

    public static function pruefe(string $roh): string
    {
        $fehler = new VerbindungFehler('Das ist keine gültige Adresse. Erwartet wird https:// und der Name des Systems, ohne Pfad.');
        $roh = trim($roh);

        if (strlen($roh) > 255 || preg_match('/[^\x21-\x7e]/', $roh) || ! is_array($t = parse_url($roh))) {
            throw $fehler;
        }

        // Nur am Entwicklungsrechner: http, Ports, interne Namen.
        $lokal = app()->environment('local');
        $schema = strtolower($t['scheme'] ?? '');
        $host = strtolower($t['host'] ?? '');

        if (isset($t['user']) || isset($t['pass']) || isset($t['query']) || isset($t['fragment'])
            || ! in_array($t['path'] ?? '', ['', '/'], true)
            || ! ($schema === 'https' || ($lokal && $schema === 'http'))
            || (isset($t['port']) && ! $lokal)
            || ! preg_match($lokal ? '/^[a-z0-9.-]+$/' : '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', $host)
        ) {
            throw $fehler;
        }

        return $schema.'://'.$host.(isset($t['port']) ? ':'.$t['port'] : '');
    }

    /** Immer aus der Konfiguration, nie aus der Anfrage (Host-Kopfzeile ist fälschbar). */
    public static function eigene(): string
    {
        try {
            return self::pruefe((string) config('app.url'));
        } catch (VerbindungFehler) {
            throw new VerbindungFehler('Die eigene Adresse (APP_URL) ist keine gültige https-Adresse.');
        }
    }

    public static function istEigene(string $adresse): bool
    {
        try {
            return $adresse === self::eigene();
        } catch (VerbindungFehler) {
            return false;
        }
    }

    public static function host(string $adresse): string
    {
        return substr($adresse, strpos($adresse, '://') + 3);
    }

    public function kennt(string $name, string $adresse): void
    {
        $this->zusaetzlich[] = ['name' => $name, 'adresse' => $adresse];
    }

    /**
     * Bekannte Gegenstellen: aus dem Code und jede, mit der gerade eine Verbindung steht.
     * Nie das eigene System, weder unter seiner Adresse noch unter seinem Namen.
     *
     * @return array<string, string> Adresse => Name
     */
    public function bekannte(): array
    {
        $liste = [];
        $ich = Person::produktName();

        foreach ([...(array) config('system-bridge.bekannt', []), ...$this->zusaetzlich] as $eintrag) {
            // Im Code steht die Adresse aus dem Betrieb. Läuft das Produkt unter einer
            // anderen (DevStack, Staging), erkennt es sich dort nur am eigenen Namen.
            if ($eintrag['name'] === $ich) {
                continue;
            }

            $liste[self::pruefe($eintrag['adresse'])] = $eintrag['name'];
        }

        foreach (Verbindung::query()->where('stand', Stand::Aktiv)->get(['gegenstelle_adresse', 'gegenstelle_name']) as $v) {
            $liste[$v->gegenstelle_adresse] ??= $v->gegenstelle_name;
        }

        return array_filter($liste, fn (string $adresse): bool => ! self::istEigene($adresse), ARRAY_FILTER_USE_KEY);
    }

    public function istBekannt(string $adresse): bool
    {
        return array_key_exists($adresse, $this->bekannte());
    }
}
