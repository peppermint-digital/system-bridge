<?php

namespace Peppermint\SystemBridge\Http\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use LogicException;
use Peppermint\SystemBridge\Geheim;
use Peppermint\SystemBridge\Modelle\Verbindung;
use Peppermint\SystemBridge\Netz\Postbote;
use Peppermint\SystemBridge\Signatur;
use Peppermint\SystemBridge\Stand;
use Peppermint\SystemBridge\Verzeichnis;
use Symfony\Component\HttpFoundation\Response;

/**
 * `verbindung:<weg>` — nur herein, wer über eine aktive Verbindung kommt, die
 * genau diesen Weg erlaubt und zu derselben Einheit gehört, für die der Weg
 * angemeldet ist. Danach: `Verbindung::aus($request)`.
 *
 * Ohne Weg (nur im Paket): jede Verbindung, auch eine noch unbestätigte.
 */
class PrueftVerbindung
{
    public function __construct(private readonly Verzeichnis $verzeichnis) {}

    public function handle(Request $request, Closure $next, ?string $weg = null): Response
    {
        $angemeldet = $weg === null ? null : ($this->verzeichnis->gebotene()[$weg]
            ?? throw new LogicException("Der Weg „{$weg}“ ist nicht angemeldet (Verbindungen::bietet)."));

        $signiert = $angemeldet?->signiert ?? false;
        $v = $signiert ? $this->nachKennung($request) : $this->nachSchluessel($request);

        if ($v === null) {
            return $this->unbekannt();
        }

        // Nicht „unbekannt“: Das ginge der Gegenseite als „getrennt“ durch.
        if ($v->ruht()) {
            return $this->antwort(503, 'Diese Verbindung ruht.');
        }

        if ($signiert) {
            try {
                $stimmt = $this->signaturStimmt($request, $v);
            } catch (DecryptException) {
                return $this->antwort(503, 'Diese Verbindung muss neu hergestellt werden.');
            }

            // Ohne „unbekannt“: Die Verbindung gibt es, nur die Unterschrift passt nicht.
            if (! $stimmt) {
                return $this->antwort(401, 'Nicht autorisiert.');
            }
        }

        if ($weg !== null) {
            if ($v->stand !== Stand::Aktiv) {
                return $this->antwort(503, 'Diese Verbindung ist noch nicht bestätigt.');
            }

            if (! in_array($weg, $v->eingang(), true)) {
                return $this->antwort(403, 'Dieser Weg ist nicht erlaubt.');
            }

            // Zweiter Riegel neben Zulassen::hole: Eine Verbindung einer anderen
            // Einheit (oder der ganzen Installation) darf diesen Weg nicht nehmen.
            if ($v->einheit_type !== $angemeldet->einheitTyp()) {
                return $this->antwort(403, 'Dieser Weg ist nicht erlaubt.');
            }
        }

        if ($v->eingang_am === null || $v->eingang_am->lt(now()->subMinute())) {
            $v->forceFill(['eingang_am' => now()])->save();
        }

        $request->attributes->set('verbindung', $v);

        return $next($request);
    }

    private function nachSchluessel(Request $request): ?Verbindung
    {
        $schluessel = (string) $request->bearerToken();

        if ($schluessel === '') {
            return null;
        }

        $hash = Geheim::hash($schluessel);

        return $this->lebende(Verbindung::query()
            ->where(fn ($q) => $q->where('eingang_hash', $hash)->orWhere('eingang_hash_neu', $hash))
            ->first());
    }

    private function nachKennung(Request $request): ?Verbindung
    {
        $kennung = (string) $request->header('Verbindung-Kennung');

        return $kennung === '' ? null : $this->lebende(Verbindung::query()->where('kennung', $kennung)->first());
    }

    private function lebende(?Verbindung $v): ?Verbindung
    {
        return match (true) {
            $v === null => null,
            $v->stand === Stand::Aktiv => $v,
            $v->stand === Stand::Unbestaetigt && $v->gueltig_bis?->isFuture() => $v,
            default => null,
        };
    }

    private function signaturStimmt(Request $request, Verbindung $v): bool
    {
        // Während des Erneuerns gelten kurz beide.
        foreach (array_filter([$v->signatur_eingang, $v->signatur_eingang_neu]) as $geheimnis) {
            if (Signatur::stimmt($geheimnis, (string) $request->header('Webhook-Signature'), (string) $request->header('Webhook-Timestamp'), $request->getContent())) {
                return true;
            }
        }

        return false;
    }

    private function unbekannt(): Response
    {
        return $this->antwort(401, 'Nicht autorisiert.')->header(Postbote::KENNT_NICHT, 'unbekannt');
    }

    private function antwort(int $status, string $text)
    {
        return response()->json(['message' => $text], $status);
    }
}
