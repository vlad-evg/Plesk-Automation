<?php

declare(strict_types=1);

use SslPlugin\Panel\PanelName;

/**
 * Loads the shared core (plib/vendor/core, the same code the cPanel plugin runs) and tells it which panel it
 * is in. Everything Plesk-specific lives in this library folder; the core never calls Plesk.
 */
final class Modules_Sslplugin_Core
{
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        require_once self::dir() . '/src/Autoload.php';
        PanelName::set('Plesk');
        self::$booted = true;
    }

    /** Folder of the shared core inside the extension. */
    public static function dir(): string
    {
        return dirname(__DIR__) . '/vendor/core';
    }

    /** Version of the shared core this build carries. */
    public static function coreVersion(): string
    {
        self::boot();

        return \SslPlugin\Version::current();
    }

    /** Version of the extension itself, from meta.xml. */
    public static function version(): string
    {
        return (string)pm_Context::getModuleInfo()->version;
    }
}
