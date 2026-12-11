<?php

namespace Peppermint\Verbindungen\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Peppermint\Verbindungen\Ablauf\Pflege;
use Peppermint\Verbindungen\Ablauf\Verbinden;
use Peppermint\Verbindungen\Ablauf\Zulassen;
use Peppermint\Verbindungen\Fehler\VerbindungFehler;
use Peppermint\Verbindungen\Geheim;
use Peppermint\Verbindungen\Modelle\Anfrage;
use Peppermint\Verbindungen\Modelle\Verbindung;
use Peppermint\Verbindungen\Stand;

/** Was die Systeme untereinander reden. */
class ApiController
{
    public function anfrage(string $kennung, Verbinden $verbinden): JsonResponse
    {
        $auskunft = $verbinden->auskunft($kennung);

        return $auskunft === null
            ? response()->json(['message' => 'Diese Anfrage gibt es nicht.'], 404)
            : response()->json($auskunft);
    }

    public function einloesen(Request $request, Zulassen $zulassen): JsonResponse
    {
        $pruefung = Validator::make($request->json()->all(), [
            'code' => ['required', 'string', 'max:200'],
            'pruefwort' => ['required', 'string', 'max:200'],
            'von' => ['required', 'string', 'max:255'],
            'schluessel' => ['required', 'string', 'min:32', 'max:200'],
            'geheimnis' => ['nullable', 'string', 'min:32', 'max:200'],
        ]);

        $antwort = $pruefung->fails() ? null : $zulassen->loeseEin($pruefung->validated());

        return $antwort === null
            ? response()->json(['message' => 'Der Einmal-Code ist ungültig oder abgelaufen.'], 400)
            : response()->json($antwort);
    }

    /** Der erste Aufruf mit dem neuen Schlüssel bestätigt die Verbindung. */
    public function stand(Request $request, Pflege $pflege): JsonResponse
    {
        $v = Verbindung::aus($request);

        if ($v->stand === Stand::Unbestaetigt && $request->bearerToken() !== null) {
            // Wer selbst angefragt hat, bestätigt sich in Verbinden::schliesseAb().
            if ($this->habeIchZugelassen($v)) {
                $pflege->aktiviere($v);
            }
        }

        return response()->json([
            'kennung' => $v->kennung,
            'stand' => $v->stand->value,
            // Nur der Hash, und nur an den, der den Schlüssel ausgestellt hat:
            // So weiß er nach einem abgebrochenen Erneuern, welcher gilt.
            'ruft_mit' => $v->lesbar() ? Geheim::hash($v->ausgang_schluessel) : '',
        ]);
    }

    public function erneuern(Request $request, Pflege $pflege): JsonResponse
    {
        $pruefung = Validator::make($request->json()->all(), [
            'schluessel' => ['required', 'string', 'min:32', 'max:200'],
            'geheimnis' => ['nullable', 'string', 'min:32', 'max:200'],
        ]);

        if ($pruefung->fails()) {
            return response()->json(['message' => 'Ungültig.'], 422);
        }

        try {
            $pflege->uebernimm(Verbindung::aus($request), $pruefung->validated()['schluessel'], $pruefung->validated()['geheimnis'] ?? null);
        } catch (VerbindungFehler $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['uebernommen' => true]);
    }

    public function trennen(Request $request, Pflege $pflege): JsonResponse
    {
        $v = Verbindung::aus($request);

        if ($v->stand === Stand::Unbestaetigt) {
            $v->delete();
        } else {
            $pflege->vonGegenseiteGetrennt($v);
        }

        return response()->json(['getrennt' => true]);
    }

    private function habeIchZugelassen(Verbindung $v): bool
    {
        return Anfrage::query()->where('verbindung_id', $v->id)->exists();
    }
}
