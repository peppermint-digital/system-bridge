<?php

namespace Peppermint\Verbindungen\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Peppermint\Verbindungen\Zugang;
use Symfony\Component\HttpFoundation\Response;

/** Seiten nur für Berechtigte, nicht einbettbar und ohne Spuren in fremden Logs. */
class DarfVerwalten
{
    public function __construct(private readonly Zugang $zugang) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->zugang->darfIrgendetwas(), 403);

        $antwort = $next($request);
        $antwort->headers->set('X-Frame-Options', 'DENY');
        $antwort->headers->set('Referrer-Policy', 'no-referrer');
        $antwort->headers->set('Cache-Control', 'no-store, private');

        return $antwort;
    }
}
