<?php

namespace Peppermint\Verbindungen;

/** HMAC-SHA256 über `<Zeitstempel>.<Rumpf>`, wie die Shop-Webhooks. Älter als fünf Minuten gilt nicht. */
final class Signatur
{
    public const TOLERANZ = 300;

    public static function bilde(string $geheimnis, int $zeit, string $rumpf): string
    {
        return 'v1='.hash_hmac('sha256', $zeit.'.'.$rumpf, $geheimnis);
    }

    public static function stimmt(string $geheimnis, string $kopf, string $zeit, string $rumpf): bool
    {
        if ($geheimnis === '' || ! ctype_digit($zeit) || abs(now()->getTimestamp() - (int) $zeit) > self::TOLERANZ) {
            return false;
        }

        $erwartet = self::bilde($geheimnis, (int) $zeit, $rumpf);

        foreach (explode(',', $kopf) as $eine) {
            if (hash_equals($erwartet, trim($eine))) {
                return true;
            }
        }

        return false;
    }
}
