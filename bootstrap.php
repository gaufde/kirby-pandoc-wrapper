<?php

use Gaufde\PandocWrapper\KirbyCommands;
use Kirby\Cms\App;

/**
 * Registers this package as a Kirby plugin. Loaded through Composer's
 * `autoload.files`, not as `index.php`, so Kirby's site/plugins loader
 * never picks it up a second time.
 */

// Outside Kirby the package is a plain library
if (!class_exists(App::class)) {
    return;
}

// Several plugins may bundle their own copy of this package
if (App::plugin('gaufde/kirby-pandoc-wrapper') !== null) {
    return;
}

App::plugin('gaufde/kirby-pandoc-wrapper', [
    'options' => [
        'binary'     => null,
        'installDir' => null,
    ],
    'commands' => [
        'pandoc:install' => KirbyCommands::install(),
    ],
], root: __DIR__);
