<?php

namespace App\Support;

use Composer\Script\Event;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;

/**
 * Composer script hooks that run inside the Composer process.
 *
 * The stock `@php artisan package:discover` script starts a child PHP process,
 * which needs proc_open. The production Plesk server disables proc_open for
 * CLI PHP, so deployments failed there. Building the package manifest here
 * does the same work without starting a new process.
 */
class ComposerScripts
{
    public static function discoverPackages(Event $event): void
    {
        $vendorDir = $event->getComposer()->getConfig()->get('vendor-dir');

        require_once $vendorDir.'/autoload.php';

        $basePath = dirname($vendorDir);

        (new PackageManifest(
            new Filesystem,
            $basePath,
            $basePath.'/bootstrap/cache/packages.php',
        ))->build();

        $event->getIO()->write('<info>Discovered packages (in-process).</info>');
    }
}
