<?php

namespace Peppermint\SystemBridge\Netz;

use Closure;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Peppermint\SystemBridge\Ablauf\Pflege;
use Peppermint\SystemBridge\Fehler\VerbindungFehler;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Signatur;
use Peppermint\SystemBridge\Stand;
use Peppermint\SystemBridge\Verzeichnis;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/** Der HTTP-Client, den ein Produkt über `$verbindung->client('<weg>')` bekommt. */
class Leitung
{
    public function __construct(private readonly Verzeichnis $verzeichnis, private readonly Pflege $pflege) {}

    public function client(Verbindung $v, string $weg): PendingRequest
    {
        if ($v->stand !== Stand::Aktiv) {
            throw new VerbindungFehler("Die Verbindung zu {$v->gegenstelle_name} ist getrennt.");
        }

        if ($v->ruht()) {
            throw new VerbindungFehler('Die Verbindung ruht: Sie gehört zu '.$v->eigene_adresse.', nicht zu diesem System.');
        }

        if (! in_array($weg, $v->ausgang(), true)) {
            throw new VerbindungFehler("{$v->gegenstelle_name} hat „{$weg}“ nicht erlaubt.");
        }

        $angemeldet = $this->verzeichnis->genutzte()[$weg] ?? null;

        // Wer sich die Verbindung selbst holt statt über Verbindungen::fuer,
        // darf damit trotzdem keinen Weg einer anderen Einheit gehen.
        if ($angemeldet !== null && $v->einheit_type !== $angemeldet->einheitTyp()) {
            throw new VerbindungFehler("„{$weg}“ gilt nicht für diese Verbindung.");
        }

        if (! $v->lesbar()) {
            throw new VerbindungFehler('Der Schlüssel ist nicht mehr lesbar. Bitte neu verbinden.');
        }

        $signiert = $angemeldet->signiert ?? false;

        if ($signiert && ! $v->signatur_ausgang) {
            throw new VerbindungFehler("Für „{$weg}“ fehlt das Signatur-Geheimnis. Bitte neu verbinden.");
        }

        $client = Http::acceptJson()
            ->baseUrl($v->gegenstelle_adresse)
            ->connectTimeout(3)
            ->timeout(10)
            ->withoutRedirecting()
            ->withMiddleware($this->buchfuehrung($v));

        if (! $signiert) {
            return $client->withToken($v->ausgang_schluessel);
        }

        $geheimnis = $v->signatur_ausgang;

        return $client->withRequestMiddleware(function (RequestInterface $r) use ($v, $geheimnis): RequestInterface {
            // Unterschrieben wird genau der Rumpf, der hinausgeht.
            $zeit = now()->getTimestamp();

            return $r->withHeader('Verbindung-Kennung', $v->kennung)
                ->withHeader('Webhook-Timestamp', (string) $zeit)
                ->withHeader('Webhook-Signature', Signatur::bilde($geheimnis, $zeit, (string) $r->getBody()));
        });
    }

    /** „Zuletzt erreicht“ und „letzter Fehler“ aus dem echten Verkehr. */
    private function buchfuehrung(Verbindung $v): Closure
    {
        return fn (callable $weiter): Closure => function (RequestInterface $r, array $optionen) use ($weiter, $v) {
            $gescheitert = function ($grund) use ($v) {
                $v->merkeFehler('Nicht erreichbar');

                return Create::rejectionFor($grund);
            };

            try {
                $versprechen = $weiter($r, $optionen);
            } catch (Throwable $e) {
                return $gescheitert($e);
            }

            return $versprechen->then(function (ResponseInterface $antwort) use ($v): ResponseInterface {
                $this->pflege->bucheAntwort($v, $antwort->getStatusCode(), $antwort->getHeaderLine(Postbote::KENNT_NICHT));

                return $antwort;
            }, $gescheitert);
        };
    }
}
