<?php

namespace Peppermint\SystemBridge;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** Wer hier handelt und welches Produkt das ist. */
final class Person
{
    public static function schluessel(): ?string
    {
        $user = Auth::user();

        return $user === null ? null : class_basename($user).'#'.$user->getAuthIdentifier();
    }

    public static function name(): ?string
    {
        $user = Auth::user();

        return $user === null ? null : Str::limit((string) ($user->name ?? self::schluessel()), 200, '');
    }

    public static function produkt(): string
    {
        return Str::limit((string) (config('system-bridge.produkt') ?? Str::slug((string) config('app.name'))), 60, '');
    }

    public static function produktName(): string
    {
        return Str::limit((string) (config('system-bridge.name') ?? config('app.name')), 120, '');
    }
}
