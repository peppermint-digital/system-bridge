<?php

namespace Peppermint\SystemBridge\Tests;

use Illuminate\Container\Container;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Peppermint\SystemBridge\Facades\Verbindungen;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Tests\Welt\FesteNamen;
use Peppermint\SystemBridge\Tests\Welt\Laden;
use Peppermint\SystemBridge\Tests\Welt\ManagerProvider;
use Peppermint\SystemBridge\Tests\Welt\Produkt;
use Peppermint\SystemBridge\Tests\Welt\SfpProvider;
use Peppermint\SystemBridge\Tests\Welt\ShopProvider;
use Peppermint\SystemBridge\Tests\Welt\Welt;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    public Welt $welt;

    protected ?Produkt $manager = null;

    protected ?Produkt $shop = null;

    protected ?Produkt $sfp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->welt = new Welt;
        FesteNamen::$ips = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        HandleExceptions::flushState($this);
        unset($this->welt, $this->manager, $this->shop, $this->sfp);
        gc_collect_cycles();
        parent::tearDown();
    }

    /** Läden: Shop hat 1 crewtex, 2 vereinsshop. Manager hat sie in UMGEKEHRTER Reihenfolge, damit Verwechslungen auffallen. */
    public function manager(array $config = []): Produkt
    {
        return $this->manager ??= tap($this->welt->baue('https://manager.test', ManagerProvider::class, $config), fn (Produkt $p) => $p->in(function (): void {
            Laden::create(['name' => 'Vereinsshop', 'slug' => 'vereinsshop']);
            Laden::create(['name' => 'Crewtex', 'slug' => 'crewtex']);
        }));
    }

    public function shop(): Produkt
    {
        return $this->shop ??= tap($this->welt->baue('https://shop.test', ShopProvider::class), fn (Produkt $p) => $p->in(function (): void {
            Laden::create(['name' => 'Crewtex', 'slug' => 'crewtex']);
            Laden::create(['name' => 'Vereinsshop', 'slug' => 'vereinsshop']);
        }));
    }

    public function sfp(): Produkt
    {
        return $this->sfp ??= $this->welt->baue('https://sfp.test', SfpProvider::class);
    }

    /** Klick „Verbinden“ bei A; gibt die Adresse zurück, zu der der Browser geht. */
    public function starte(Produkt $a, Produkt $b, string $einheit = ''): string
    {
        $antwort = $a->rufe('POST', '/verbindungen/anfragen', ['adresse' => $b->adresse, 'einheit' => $einheit]);

        return Produkt::ziel($antwort) ?? throw new \RuntimeException("Kein Ziel: {$antwort->getStatusCode()} {$antwort->headers->get('Location')} ".substr(strip_tags($antwort->getContent()), 0, 400));
    }

    /** Klick „Zulassen“ bei B; gibt die Adresse zurück, zu der der Browser zurückgeht. */
    public function erlaube(Produkt $b, string $link, ?string $einheit = null): string
    {
        $frage = $b->seite('GET', $link);

        if (($frage['schritt'] ?? null) !== 'frage') {
            throw new \RuntimeException('Keine Frage: '.json_encode($frage, JSON_UNESCAPED_UNICODE));
        }

        return Produkt::ziel($b->rufe('POST', '/verbindungen/zulassen', ['vorgang' => $frage['vorgang'], 'einheit' => $einheit])) ?? throw new \RuntimeException('Kein Ziel');
    }

    /** Der ganze Weg. @return array die Seite bei A nach der Rückkehr */
    public function verbinde(Produkt $a, Produkt $b, string $einheitA = '', ?string $einheitB = null): array
    {
        return $a->seite('GET', $this->erlaube($b, $this->starte($a, $b, $einheitA), $einheitB));
    }

    /** Shop „crewtex“ (hier 1) mit Manager-Laden „crewtex“ (dort 2). */
    public function verbindeShop(): array
    {
        return $this->verbinde($this->shop(), $this->manager(), 'shop:1', '2');
    }

    /** Der Shop schickt dem Manager eine Bestellung für einen seiner Läden. */
    public function bestelle(int $laden = 1): ?Response
    {
        return $this->shop()->in(fn () => Verbindungen::fuer('shop.bestellungen', $laden)
            ?->client('shop.bestellungen')->post('/api/shop/orders', ['nr' => 7]));
    }

    public function staende(Produkt $p): array
    {
        return array_map(fn (Verbindung $v): string => $v->stand->value, $p->verbindungen());
    }
}
