<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Inertia\ServiceProvider as InertiaServiceProvider;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Netz\Namensaufloesung;
use Peppermint\SystemBridge\SystemBridgeServiceProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Ein Produkt: eigene Anwendung, eigene Datenbank, eigener Schlüssel, eigene Browsersitzung. */
final class Produkt
{
    public Application $app;

    /** Was der Browser als Sec-Fetch-Site schickt: CSRF-Schutz wie im Betrieb. */
    public string $herkunft = 'same-origin';

    /** @var array<string, string> Kekse des Browsers bei diesem Produkt */
    private array $kekse = [];

    public function __construct(private Welt $welt, public string $adresse, string $provider, array $config)
    {
        Erbauer::$umgebung = function ($app) use ($adresse, $config): void {
            $app['config']->set([
                'app.url' => $adresse,
                'app.key' => 'base64:'.base64_encode(random_bytes(32)),
                'app.debug' => false,
                'database.default' => 'testing',
                'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
                'session.driver' => 'array',
                'cache.default' => 'array',
                'system-bridge.bekannt' => [
                    ['name' => 'Manager', 'adresse' => 'https://manager.test'],
                    ['name' => 'Shop', 'adresse' => 'https://shop.test'],
                    ['name' => 'SFP', 'adresse' => 'https://sfp.test'],
                    ['name' => 'Manager 2', 'adresse' => 'https://manager2.test'],
                ],
                ...$config,
            ]);
            // Wie im Betrieb: strenge Adressen, CSRF an.
            $app['env'] = 'production';
            $app->bind(Namensaufloesung::class, fn () => new FesteNamen);
        };

        $this->app = Erbauer::create(options: ['extra' => ['providers' => [InertiaServiceProvider::class, SystemBridgeServiceProvider::class, $provider], 'dont-discover' => ['*']]]);

        $this->in(function () use ($provider): void {
            $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->call('migrate', ['--force' => true]);
            $provider::tabellen();
            $this->app->make(Factory::class)->fake(fn ($r) => $this->welt->leite($this, $r));
            $this->app['auth']->guard()->setUser(new GenericUser(['id' => 1, 'name' => 'Ada', 'admin' => true, 'remember_token' => null]));
        });
    }

    public function schalteEin(): void
    {
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        Model::setConnectionResolver($this->app['db']);
        Model::setEventDispatcher($this->app['events']);
    }

    /** @template T  @param  Closure(self): T  $tat  @return T */
    public function in(Closure $tat): mixed
    {
        return $this->welt->in($this, $tat);
    }

    public function meldeAn(array $person): void
    {
        $this->app['auth']->guard()->setUser(new GenericUser($person + ['name' => 'X', 'remember_token' => null]));
    }

    public function meldeAb(): void
    {
        $this->app['auth']->forgetGuards();
    }

    /** Neuer Browser: die Sitzung ist weg. */
    public function neuerBrowser(): void
    {
        $this->kekse = [];
    }

    /** Server zu Server. */
    public function server(\Illuminate\Http\Client\Request $r): Response
    {
        $kopf = [];
        foreach ($r->headers() as $name => $werte) {
            $n = strtoupper(str_replace('-', '_', $name));
            $kopf[in_array($n, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $n : 'HTTP_'.$n] = $werte[0];
        }

        return $this->verarbeite(Request::create($r->url(), $r->method(), [], [], [], $kopf, $r->body()));
    }

    /** Als Inertia-Aufruf, wie ihn die Seite macht. Folgt Weiterleitungen NICHT. */
    public function rufe(string $methode, string $pfad, array $daten = []): Response
    {
        // Im Betrieb ist jeder Aufruf ein frischer Prozess; hier bliebe der
        // Inhalt der letzten Sitzung im Speicher liegen.
        $this->app['session']->driver()->flush();

        $request = Request::create(str_starts_with($pfad, 'https://') ? $pfad : $this->adresse.$pfad, $methode, $daten, $this->kekse, [], [
            'HTTP_X_INERTIA' => 'true', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_SEC_FETCH_SITE' => $this->herkunft, 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml',
        ]);
        $antwort = $this->verarbeite($request);

        foreach ($antwort->headers->getCookies() as $keks) {
            $this->kekse[$keks->getName()] = $keks->getValue();
        }

        return $antwort;
    }

    /** Ruft auf, folgt Weiterleitungen im eigenen Haus und gibt die Props der Seite zurück. */
    public function seite(string $methode, string $pfad, array $daten = []): array
    {
        $antwort = $this->rufe($methode, $pfad, $daten);

        while (in_array($antwort->getStatusCode(), [302, 303], true)) {
            $ort = $antwort->headers->get('Location');

            if (! str_starts_with($ort, $this->adresse)) {
                throw new RuntimeException('Weiterleitung nach draußen: '.$ort);
            }

            $fehler = $this->fehlerDerSitzung();
            $antwort = $this->rufe('GET', $ort);
        }

        $props = json_decode($antwort->getContent(), true)['props'] ?? throw new RuntimeException("Keine Seite ({$antwort->getStatusCode()}): ".substr($antwort->getContent(), 0, 300));

        return [...$props, 'fehler_felder' => $fehler ?? []];
    }

    /** Wohin Inertia::location den Browser schickt. */
    public static function ziel(Response $antwort): ?string
    {
        return $antwort->headers->get('X-Inertia-Location');
    }

    /** @return list<Verbindung> */
    public function verbindungen(): array
    {
        return $this->in(fn () => Verbindung::query()->orderBy('id')->get()->all());
    }

    private array $letzteFehler = [];

    private function fehlerDerSitzung(): array
    {
        return $this->letzteFehler;
    }

    private function verarbeite(Request $request): Response
    {
        return $this->in(function () use ($request): Response {
            $vorher = $this->app->bound('request') ? $this->app['request'] : null;
            $kernel = $this->app->make(Kernel::class);
            $antwort = $kernel->handle($request);

            if ($request->hasSession()) {
                $tasche = $request->session()->get('errors');
                $this->letzteFehler = $tasche ? array_map(fn ($f) => $f[0], $tasche->getBag('default')->getMessages()) : [];
            }

            $kernel->terminate($request, $antwort);

            if ($vorher !== null) {
                $this->app->instance('request', $vorher);
            }

            if ($antwort->getStatusCode() === 500 && isset($antwort->exception)) {
                throw $antwort->exception;
            }

            return $antwort;
        });
    }
}
