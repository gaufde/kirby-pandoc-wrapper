<?php

namespace Gaufde\PandocWrapper\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks which copy of the wrapper wins when several plugins bundle their
 * own. Every fixture plugin gets a real `composer install`, since the
 * selection relies on how Composer registers loaders and runs
 * autoload.files, and every scenario boots Kirby in a fresh process.
 *
 * Plugins load alphabetically, so "a" registers its autoloader first and
 * "b" ends up at the front of the autoload queue.
 */
final class BundledCopiesTest extends TestCase
{
    private const PACKAGE = 'gaufde/kirby-pandoc-wrapper';

    private static string $source;
    private string $site;

    public static function setUpBeforeClass(): void
    {
        // Only the files a release ships; copying the repo would drag vendor/ along
        self::$source = self::tempDir();
        $root = dirname(__DIR__);
        self::exec('cp -R ' . implode(' ', array_map(
            'escapeshellarg',
            ["{$root}/bootstrap.php", "{$root}/composer.json", "{$root}/src", self::$source]
        )));
    }

    public static function tearDownAfterClass(): void
    {
        self::exec('rm -rf ' . escapeshellarg(self::$source));
    }

    protected function setUp(): void
    {
        $this->site = self::tempDir();
    }

    protected function tearDown(): void
    {
        self::exec('rm -rf ' . escapeshellarg($this->site));
    }

    public function testNewestCopyWinsWhenRegisteredFirst(): void
    {
        $this->plugin('a', '0.2.0');
        $this->plugin('b', '0.1.0');

        $result = $this->boot();

        $this->assertAllFrom('a', $result);
        $this->assertSame('reached', $result['command']);
    }

    public function testNewestCopyWinsWhenRegisteredLast(): void
    {
        $this->plugin('a', '0.1.0');
        $this->plugin('b', '0.2.0');

        $this->assertAllFrom('b', $this->boot());
    }

    public function testPlainBranchRanksBelowReleases(): void
    {
        $this->plugin('a', '0.1.0');
        $this->plugin('b', 'dev-main');

        $this->assertAllFrom('a', $this->boot());
    }

    public function testBranchAliasRanksAboveItsReleases(): void
    {
        $this->plugin('a', '0.1.x-dev');
        $this->plugin('b', '0.1.5');

        $this->assertAllFrom('a', $this->boot());
    }

    public function testClassLoadedDuringPluginLoadingPinsTheRest(): void
    {
        $this->plugin('a', '0.2.0');
        $this->plugin('b', '0.1.0', loadsEarly: true);

        $this->assertAllFrom('b', $this->boot());
    }

    public function testSingleCopyAddsNoAutoloader(): void
    {
        $this->plugin('a', '0.1.0');

        $result = $this->boot();

        $this->assertAllFrom('a', $result);
        $this->assertSame([0], $result['loaders']);
        $this->assertSame('reached', $result['command']);
    }

    public function testSelectionRunsOncePerProcess(): void
    {
        $this->plugin('a', '0.2.0');
        $this->plugin('b', '0.1.0');

        $result = $this->boot(apps: 3);

        $this->assertAllFrom('a', $result);
        $this->assertSame([1, 1, 1], $result['loaders']);
    }

    /**
     * Plugins often ship an optimized vendor/, where Composer finds the
     * wrapper through a class map instead of PSR-4.
     */
    #[DataProvider('optimizedAutoloaders')]
    public function testNewestCopyWinsWithOptimizedAutoloaders(?string $newest, ?string $older): void
    {
        $this->plugin('a', '0.2.0', autoloader: $newest);
        $this->plugin('b', '0.1.0', autoloader: $older);

        $result = $this->boot();

        $this->assertAllFrom('a', $result);
        $this->assertSame('reached', $result['command']);
    }

    public static function optimizedAutoloaders(): array
    {
        return [
            'class map, authoritative' => ['--optimize-autoloader', '--classmap-authoritative'],
            'authoritative, plain'     => ['--classmap-authoritative', null],
            'plain, authoritative'     => [null, '--classmap-authoritative'],
        ];
    }

    /**
     * Creates site/plugins/{name} bundling the wrapper at $version.
     *
     * @param string|null $autoloader Extra `composer install` flag, e.g. --optimize-autoloader
     */
    private function plugin(string $name, string $version, bool $loadsEarly = false, ?string $autoloader = null): void
    {
        $dir = "{$this->site}/site/plugins/{$name}";
        mkdir($dir, 0755, true);

        file_put_contents("{$dir}/composer.json", json_encode([
            'name'         => "test/{$name}",
            'repositories' => [
                ['packagist.org' => false],
                [
                    'type'    => 'path',
                    'url'     => self::$source,
                    'options' => ['symlink' => false, 'versions' => [self::PACKAGE => $version]],
                ],
            ],
            'require'           => [self::PACKAGE => $version],
            'minimum-stability' => 'dev',
            'config'            => ['platform-check' => false],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        file_put_contents("{$dir}/index.php", implode("\n", [
            '<?php',
            "require __DIR__ . '/vendor/autoload.php';",
            $loadsEarly ? 'class_exists(Gaufde\PandocWrapper\Installer::class);' : '',
            "Kirby\\Cms\\App::plugin('test/{$name}', []);",
        ]));

        self::exec(
            'composer install --no-interaction --no-progress --quiet ' .
            ($autoloader ?? '') . ' -d ' . escapeshellarg($dir)
        );
    }

    /**
     * @return array{classes: array<string, string>, loaders: int[], command: string}
     */
    private function boot(int $apps = 1): array
    {
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY,
            '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED),
            '-d', 'display_errors=stderr',
            __DIR__ . '/scenario.php',
            $this->site,
            (string)$apps,
        ]));

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout  = stream_get_contents($pipes[1]);
        $stderr  = stream_get_contents($pipes[2]);
        proc_close($process);

        $result = json_decode($stdout, true);
        $this->assertIsArray($result, "Scenario failed:\n{$stdout}\n{$stderr}");

        return $result;
    }

    private function assertAllFrom(string $plugin, array $result): void
    {
        $this->assertSame(
            ['Pandoc' => $plugin, 'Installer' => $plugin, 'KirbyCommands' => $plugin],
            $result['classes']
        );
    }

    private static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/pandoc-wrapper-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        return realpath($dir);
    }

    private static function exec(string $command): void
    {
        exec($command . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new \RuntimeException("Command failed: {$command}\n" . implode("\n", $output));
        }
    }
}
