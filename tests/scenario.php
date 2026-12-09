<?php

/**
 * Boots Kirby on a fixture site and prints, as JSON, which bundled copy
 * each wrapper class came from. Runs in its own process because PHP can
 * never unload a class.
 *
 * Usage: php scenario.php <site dir> [<number of App instances>]
 */

use Gaufde\PandocWrapper\Pandoc;
use Kirby\Cms\App;

$loader = require dirname(__DIR__) . '/vendor/autoload.php';

// The repo is the package under test, not a bundled copy
$loader->setPsr4('Gaufde\\PandocWrapper\\', []);
if ($loader->findFile(Pandoc::class) !== false) {
    fwrite(STDERR, "The root autoloader still finds the wrapper; regenerate it without --optimize.\n");
    exit(1);
}

$siteDir = $argv[1];
$apps    = (int)($argv[2] ?? 1);

$before  = count(spl_autoload_functions());
$plugins = count(glob("{$siteDir}/site/plugins/*/vendor"));
$loaders = [];

for ($i = 0; $i < $apps; $i++) {
    $kirby = new App(['roots' => ['index' => $siteDir, 'site' => "{$siteDir}/site"]]);

    // Autoloaders added beyond each plugin's own Composer loader
    $loaders[] = count(spl_autoload_functions()) - $before - $plugins;
}

$classes = [];
foreach (['Pandoc', 'Installer', 'KirbyCommands'] as $class) {
    $file = (new ReflectionClass("Gaufde\\PandocWrapper\\{$class}"))->getFileName();
    $classes[$class] = preg_match('#/site/plugins/([^/]+)/#', $file, $matches) ? $matches[1] : $file;
}

// Stops the command at its first call, before anything is downloaded
$cli = new class {
    public function kirby(): never
    {
        throw new RuntimeException('reached');
    }
};

try {
    $kirby->extension('commands', 'pandoc:install')['command']($cli);
    $command = 'returned';
} catch (RuntimeException $e) {
    $command = $e->getMessage();
}

echo json_encode(['classes' => $classes, 'loaders' => $loaders, 'command' => $command]);
