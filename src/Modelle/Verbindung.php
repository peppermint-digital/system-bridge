<?php

namespace Peppermint\SystemBridge\Modelle;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Peppermint\SystemBridge\Adresse;
use Peppermint\SystemBridge\Einheiten\Einheit;
use Peppermint\SystemBridge\Netz\Leitung;
use Peppermint\SystemBridge\Stand;
use Peppermint\SystemBridge\Verzeichnis;

/**
 * @property int $id
 * @property string $kennung
 * @property string|null $einheit_type
 * @property string|null $einheit_id
 * @property string $gegenstelle_adresse
 * @property string $gegenstelle_name
 * @property array{eingang?: list<string>, ausgang?: list<string>} $wege
 * @property list<string>|null $ist_standard_fuer
 * @property string|null $ausgang_schluessel
 * @property string|null $signatur_eingang
 * @property string|null $signatur_eingang_neu
 * @property string|null $signatur_ausgang
 * @property Stand $stand
 */
class Verbindung extends Model
{
    protected $table = 'verbindungen';

    protected $guarded = [];

    protected $hidden = [
        'eingang_hash', 'eingang_hash_neu', 'ausgang_schluessel',
        'signatur_eingang', 'signatur_eingang_neu', 'signatur_ausgang',
    ];

    protected function casts(): array
    {
        return [
            'wege' => 'array',
            'ist_standard_fuer' => 'array',
            'ausgang_schluessel' => 'encrypted',
            'signatur_eingang' => 'encrypted',
            'signatur_eingang_neu' => 'encrypted',
            'signatur_ausgang' => 'encrypted',
            'stand' => Stand::class,
            'gueltig_bis' => 'datetime',
            'ausgang_ok_am' => 'datetime',
            'eingang_am' => 'datetime',
            'getrennt_am' => 'datetime',
        ];
    }

    /** Die Verbindung, über die der laufende Aufruf hereinkam (hinter `verbindung:<weg>`). */
    public static function aus(Request $request): ?self
    {
        return $request->attributes->get('verbindung');
    }

    /** @return list<string> Wege, auf denen die Gegenseite mich rufen darf */
    public function eingang(): array
    {
        return array_values($this->wege['eingang'] ?? []);
    }

    /** @return list<string> Wege, auf denen ich die Gegenseite rufen darf */
    public function ausgang(): array
    {
        return array_values($this->wege['ausgang'] ?? []);
    }

    public function einheit(): ?Einheit
    {
        return app(Verzeichnis::class)->einheit($this->einheit_type, $this->einheit_id);
    }

    /**
     * Wurde die Datenbank auf ein anderes System kopiert (Staging)? Dann darf
     * von dort nichts hinaus und nichts herein.
     */
    public function ruht(): bool
    {
        return ! Adresse::istEigene($this->eigene_adresse);
    }

    /** Falsch nach einem Wechsel von APP_KEY: dann hilft nur neu verbinden. */
    public function lesbar(): bool
    {
        try {
            return $this->ausgang_schluessel !== null && [$this->signatur_eingang, $this->signatur_ausgang] !== [];
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * HTTP-Client zur Gegenseite für genau diesen Weg: Adresse, Nachweis und
     * Zustand sind erledigt, ohne Weiterleitungen (aus einem POST würde ein GET).
     */
    public function client(string $weg): PendingRequest
    {
        return app(Leitung::class)->client($this, $weg);
    }

    /** Hält einen Fehler fest, ohne je am Speichern zu scheitern. */
    public function merkeFehler(?string $fehler): void
    {
        $this->forceFill(['letzter_fehler' => $fehler === null ? null : Str::limit($fehler, 250, '')])->save();
    }

    /** Alles unbrauchbar machen; die Zeile bleibt als Nachweis. */
    public function entwerte(Stand $stand, ?string $grund = null): void
    {
        $this->forceFill([
            'stand' => $stand,
            'eingang_hash' => null,
            'eingang_hash_neu' => null,
            'ausgang_schluessel' => null,
            'signatur_eingang' => null,
            'signatur_eingang_neu' => null,
            'signatur_ausgang' => null,
            'ist_standard_fuer' => [],
            'getrennt_am' => now(),
            'letzter_fehler' => $grund,
        ])->save();
    }
}
