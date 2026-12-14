<?php

use Composer\Autoload\ClassLoader;
use Gaufde\PandocWrapper\KirbyCommands;
use Gaufde\PandocWrapper\Pandoc;
use Kirby\CLI\CLI;
use Kirby\Cms\App;

/**
 * Registers this package as a Kirby plugin. Loaded through Composer's
 * `autoload.files`, not as `index.php`, so Kirby's site/plugins loader
 * never picks it up a second time.
 *
 * Several plugins may bundle their own copy of this package. Composer runs
 * this file once per request, from whichever copy loads first, so:
 *  - nothing here may load a wrapper class, or that class would be pinned
 *    to the first copy instead of the newest one;
 *  - the copy selection below must stay small and stable, because old
 *    releases keep running it for as long as plugins ship them.
 *
 * Old releases' selection code finds newer copies through these, so they
 * must never change: the class Gaufde\PandocWrapper\Pandoc, the package
 * name gaufde/kirby-pandoc-wrapper and its `version` entry in Composer's
 * installed.php, and the system.loadPlugins:after hook.
 * tests/BundledCopiesTest.php covers the selection.
 */

// Outside Kirby the package is a plain library
if (!class_exists(App::class)) {
    return;
}

if (App::plugin('gaufde/kirby-pandoc-wrapper') !== null) {
    return;
}

App::plugin('gaufde/kirby-pandoc-wrapper', [
    'options' => [
        'binary'       => null,
        'installDir'   => null,
        // null uses the defaults in Pandoc; false turns a limit off
        'timeout'      => null,
        'memoryLimit'  => null,
        'maxInputSize' => null,
    ],
    'hooks' => [
        // Every plugin has registered its autoloader by now. Not static:
        // Kirby binds hooks to the app
        'system.loadPlugins:after' => function (): void {
            static $done = false;

            // Composer 1 loaders can't be listed; fall back to Composer's own order
            if ($done || !method_exists(ClassLoader::class, 'getRegisteredLoaders')) {
                return;
            }
            $done = true;

            $prefix = 'Gaufde\\PandocWrapper\\';
            $newest = null;
            $loaded = array_filter(get_declared_classes(), static fn ($class) => str_starts_with($class, $prefix));
            // ::class is only a string; it never loads the class
            $probe  = $loaded === [] ? Pandoc::class : reset($loaded);

            // Copies of the wrapper, found without reading any installed.php,
            // so a site with a single copy pays almost nothing
            $loaders = array_filter(
                ClassLoader::getRegisteredLoaders(),
                static fn ($loader) => $loader->findFile($probe) !== false
            );

            if ($loaded !== []) {
                // A class already loaded before this hook pins every other class to its copy
                $pinTo  = (new ReflectionClass($probe))->getFileName();
                $newest = array_values(array_filter(
                    $loaders,
                    static fn ($loader) => ($file = $loader->findFile($probe)) !== false && realpath($file) === $pinTo
                ))[0] ?? null;
            } elseif (count($loaders) > 1) {
                $newestVersion = '0';
                foreach ($loaders as $vendorDir => $loader) {
                    $installed = "{$vendorDir}/composer/installed.php";
                    $version   = is_file($installed)
                        ? ((require $installed)['versions']['gaufde/kirby-pandoc-wrapper']['version'] ?? '')
                        : '';

                    // Branch aliases (0.1.x-dev) normalize to 0.1.9999999.9999999-dev and
                    // compare by their numbers; plain branches (dev-main) rank lowest
                    $version = preg_match('/^\d+(\.\d+)*/', $version, $matches) ? $matches[0] : '0';

                    if ($newest === null || version_compare($version, $newestVersion, '>')) {
                        [$newest, $newestVersion] = [$loader, $version];
                    }
                }
            }

            if ($newest === null) {
                return;
            }

            spl_autoload_register(static function (string $class) use ($newest, $prefix): void {
                if (str_starts_with($class, $prefix)) {
                    $newest->loadClass($class);
                }
            }, true, true);
        },
    ],
    'commands' => [
        'pandoc:install' => [
            'description' => 'Download and verify the pinned pandoc release for this server',
            'args'        => [
                'dir' => [
                    'prefix'      => 'd',
                    'longPrefix'  => 'dir',
                    'description' => 'Install directory (default: gaufde.kirby-pandoc-wrapper.installDir option or {cache root}/pandoc)',
                ],
                'force' => [
                    'prefix'      => 'f',
                    'longPrefix'  => 'force',
                    'description' => 'Re-download even if already installed',
                    'noValue'     => true,
                ],
            ],
            // Resolved only when the command runs, from the selected copy
            'command' => /** @param CLI $cli */ static fn ($cli) => KirbyCommands::run($cli),
        ],
    ],
], root: __DIR__);
