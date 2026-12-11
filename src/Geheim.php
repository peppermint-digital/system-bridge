<?php

namespace Peppermint\Verbindungen;

final class Geheim
{
    /** 256 Bit, URL-tauglich, 43 Zeichen. */
    public static function neu(): string
    {
        return self::base64url(random_bytes(32));
    }

    public static function hash(string $wert): string
    {
        return hash('sha256', $wert);
    }

    /** PKCE, S256. */
    public static function summe(string $pruefwort): string
    {
        return self::base64url(hash('sha256', $pruefwort, true));
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
