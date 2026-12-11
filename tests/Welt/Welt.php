<?php

namespace Peppermint\SystemBridge\Tests\Welt;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use RuntimeException;

/** Mehrere Produkte in einem Test. HTTP des einen landet im Kernel des anderen. */
final class Welt
{
    /** @var array<string, Produkt> Adresse => Produkt */
    private array $produkte = [];

    /** @var list<Produkt> */
    private array $stapel = [];

    /** @var list<array{von: string, an: string, pfad: string, methode: string, rumpf: string}> Alles, was zwischen den Servern lief */
    public array $verkehr = [];

    /** @var array<string, true> Adressen, die gerade nicht antworten */
    public array $tot = [];

    /** Schaltet sich vor jede Zustellung; gibt es etwas zurück, ist das die Antwort. */
    public ?Closure $dazwischen = null;

    /** @param  class-string  $provider */
    public function baue(string $adresse, string $provider, array $config = []): Produkt
    {
        return $this->produkte[$adresse] = new Produkt($this, $adresse, $provider, $config);
    }

    public function produkt(string $adresse): ?Produkt
    {
        return $this->produkte[$adresse] ?? null;
    }

    public function in(Produkt $p, Closure $tat): mixed
    {
        $this->stapel[] = $p;
        $p->schalteEin();

        try {
            return $tat($p);
        } finally {
            array_pop($this->stapel);
            $this->stapel === [] ? null : end($this->stapel)->schalteEin();
        }
    }

    public function leite(Produkt $von, Request $r): mixed
    {
        $teile = parse_url($r->url());
        $adresse = $teile['scheme'].'://'.$teile['host'];
        $this->verkehr[] = ['von' => $von->adresse, 'an' => $adresse, 'pfad' => $teile['path'] ?? '/', 'methode' => $r->method(), 'rumpf' => $r->body()];

        if ($this->dazwischen !== null && ($antwort = ($this->dazwischen)($r, $adresse)) !== null) {
            return $antwort;
        }

        if (isset($this->tot[$adresse])) {
            throw new ConnectionException('tot');
        }

        $ziel = $this->produkte[$adresse] ?? throw new ConnectionException('gibt es nicht: '.$adresse);
        $antwort = $ziel->server($r);

        if ($antwort->getStatusCode() === 500) {
            throw new RuntimeException('500 in '.$adresse.$teile['path'].': '.($antwort->exception ?? ''), 0, $antwort->exception ?? null);
        }

        return Factory::response($antwort->getContent(), $antwort->getStatusCode(), $antwort->headers->all());
    }

    /** @return list<string> */
    public function pfadeAn(string $adresse): array
    {
        return array_values(array_map(fn ($v) => $v['methode'].' '.$v['pfad'], array_filter($this->verkehr, fn ($v) => $v['an'] === $adresse)));
    }
}
