<?php

namespace Peppermint\Verbindungen\Tests\Welt;

use Closure;
use Orchestra\Testbench\Foundation\Application;

/** Setzt die Konfiguration, bevor die Provider starten. */
final class Erbauer extends Application
{
    public static ?Closure $umgebung = null;

    protected function defineEnvironment($app): void
    {
        (self::$umgebung)($app);
    }

    protected function getEnvironmentSetUp($app): void
    {
        (self::$umgebung)($app);
    }
}
