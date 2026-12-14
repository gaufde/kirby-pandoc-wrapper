<?php

namespace Gaufde\PandocWrapper;

use Exception;
use Kirby\CLI\CLI;
use Throwable;

/**
 * Kirby CLI command actions. bootstrap.php registers the commands
 * themselves, so loading them never loads this class.
 */
final class KirbyCommands
{
    /**
     * Action of `kirby pandoc:install`.
     *
     * @param CLI $cli
     */
    public static function run($cli): void
    {
        $cli->kirby();

        $dir = $cli->arg('dir') ?: Pandoc::defaultInstallDir();

        try {
            if ($dir === null) {
                throw new Exception('No install directory found; pass one with --dir.');
            }
            $binary = (new Installer($dir))->install(
                (bool)$cli->arg('force'),
                static function (string $message) use ($cli): void {
                    $cli->out($message);
                }
            );
        } catch (Throwable $e) {
            $cli->error($e->getMessage());
            return;
        }

        $cli->success("Pandoc ready: {$binary}");
    }
}
