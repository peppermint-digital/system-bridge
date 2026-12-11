<?php

namespace Peppermint\SystemBridge\Modelle;

use Illuminate\Database\Eloquent\Model;

/**
 * Ein laufender Verbindungsvorgang.
 * `ausgehend` = ich habe „Verbinden“ geklickt; `eingehend` = ich habe „Zulassen“ geklickt.
 *
 * @property array{bietet: list<string>, nutzt: list<string>}|array{eingang: list<string>, ausgang: list<string>} $wege
 * @property array<string, string|null>|null $gegenstelle
 */
class Anfrage extends Model
{
    public const AUSGEHEND = 'ausgehend';

    public const EINGEHEND = 'eingehend';

    protected $table = 'verbindungs_anfragen';

    protected $guarded = [];

    protected $hidden = ['pkce_pruefwort', 'code_hash', 'state_hash', 'kennung_hash'];

    protected function casts(): array
    {
        return [
            'pkce_pruefwort' => 'encrypted',
            'gegenstelle' => 'array',
            'wege' => 'array',
            'gueltig_bis' => 'datetime',
            'benutzt_am' => 'datetime',
        ];
    }

    public function offen(): bool
    {
        return $this->benutzt_am === null && $this->gueltig_bis->isFuture();
    }

    /**
     * Einlösen: prüfen und markieren in EINEM Schritt. Von zwei gleichzeitigen
     * Aufrufen bekommt genau einer `true`.
     */
    public function verbrauche(): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->whereNull('benutzt_am')
            ->where('gueltig_bis', '>', now())
            ->update(['benutzt_am' => now()]) === 1;
    }

    public static function raeumeAuf(): void
    {
        static::query()->where('created_at', '<', now()->subDay())->delete();
        Verbindung::query()->where('stand', 'unbestaetigt')->where('gueltig_bis', '<', now())->delete();
    }
}
