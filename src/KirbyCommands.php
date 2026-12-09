<?php

namespace Gaufde\PandocWrapper;

use Throwable;

/**
 * Kirby CLI command actions. bootstrap.php registers the commands
 * themselves, so loading them never loads this class.
 */
class KirbyCommands
{
    /**
     * Action of `kirby pandoc:install`.
     */
    public static function run($cli): void
    {
        $cli->kirby();

        $dir = $cli->arg('dir') ?: Pandoc::defaultInstallDir();

        try {
            $binary = (new Installer($dir))->install(
                (bool)$cli->arg('force'),
                static fn (string $message) => $cli->out($message)
            );
        } catch (Throwable $e) {
            $cli->error($e->getMessage());
            return;
        }

        $cli->success("Pandoc ready: {$binary}");
    }
}
