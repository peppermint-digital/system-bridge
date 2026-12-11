<?php

namespace Peppermint\SystemBridge\Facades;

use Illuminate\Support\Facades\Facade;
use Peppermint\SystemBridge\Verzeichnis;

/**
 * @method static void bietet(string $weg, string $text, ?string $einheit = null, bool $signiert = false)
 * @method static void nutzt(string $weg, string $text, ?string $einheit = null, bool $einzig = false, bool $signiert = false)
 * @method static void kenntAdresse(string $name, string $adresse)
 * @method static \Peppermint\SystemBridge\Modelle\Verbindung|null fuer(string $weg, \Illuminate\Database\Eloquent\Model|string|int|null $einheit = null)
 * @method static \Illuminate\Support\Collection<int, \Peppermint\SystemBridge\Modelle\Verbindung> alle(string $weg, \Illuminate\Database\Eloquent\Model|string|int|null $einheit = null)
 *
 * @see Verzeichnis
 */
class Verbindungen extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return Verzeichnis::class;
    }
}
