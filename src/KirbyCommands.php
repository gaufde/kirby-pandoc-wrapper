<?php

namespace Gaufde\PandocWrapper;

use Throwable;

/**
 * Kirby CLI command definitions for plugins that depend on this package:
 *
 *     'commands' => [
 *         'pandoc:install' => \Gaufde\PandocWrapper\KirbyCommands::install(),
 *     ],
 */
class KirbyCommands
{
    public static function install(): array
    {
        return [
            'description' => 'Download and verify pandoc ' . Installer::VERSION . ' for this server',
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
            'command' => static function ($cli): void {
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
            },
        ];
    }
}
