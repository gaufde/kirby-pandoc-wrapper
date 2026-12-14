<?php

namespace Gaufde\PandocWrapper\Tests;

use Gaufde\PandocWrapper\Pandoc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks version detection, its cache and isAtLeast() against a real
 * pandoc. Versions are cached per binary path for the whole process, so
 * every test reaches pandoc through a symlink of its own.
 */
final class VersionTest extends TestCase
{
    use RealPandoc;

    private string $dir;
    private string $binary;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pandoc-wrapper-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->binary = "{$this->dir}/pandoc";
        symlink(self::pandocBinary(), $this->binary);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testReportsVersion(): void
    {
        $this->assertMatchesRegularExpression('/^\d+(\.\d+)+$/', (string)(new Pandoc(binary: $this->binary))->version());
    }

    public function testCachesVersionPerBinary(): void
    {
        $first   = new Pandoc(binary: $this->binary);
        $second  = new Pandoc(binary: $this->binary);
        $version = $first->version();

        // Pandoc can't start any more, so a version now can only come from the cache
        unlink($this->binary);

        $this->assertNotNull($version);
        $this->assertSame($version, $first->version());
        $this->assertSame($version, $second->version());
    }

    public function testRetriesUnknownVersion(): void
    {
        $this->assertNull((new Pandoc(binary: $this->binary, timeout: 0.000001))->version());
        $this->assertNotNull((new Pandoc(binary: $this->binary))->version());
    }

    public function testIsAtLeast(): void
    {
        $pandoc  = new Pandoc(binary: $this->binary);
        $version = (string)$pandoc->version();
        $parts   = array_map('intval', explode('.', $version));

        $this->assertTrue($pandoc->isAtLeast($version));
        $this->assertTrue($pandoc->isAtLeast("{$version}.0"));
        $this->assertTrue($pandoc->isAtLeast('2.15'));
        $this->assertTrue($pandoc->isAtLeast((string)$parts[0]));
        $this->assertFalse($pandoc->isAtLeast("{$parts[0]}." . ($parts[1] + 1)));
        $this->assertFalse($pandoc->isAtLeast((string)($parts[0] + 1)));
    }

    public function testUnknownVersionIsNotAtLeastAnything(): void
    {
        $this->assertFalse((new Pandoc(binary: $this->binary, timeout: 0.000001))->isAtLeast('1'));
    }

    #[DataProvider('invalidMinimums')]
    public function testRejectsInvalidMinimum(string $minimum): void
    {
        $this->expectExceptionMessage('Invalid pandoc version');
        (new Pandoc(binary: $this->binary))->isAtLeast($minimum);
    }

    public static function invalidMinimums(): array
    {
        return [
            'empty'       => [''],
            'operator'    => ['>=3.1'],
            'wildcard'    => ['3.x'],
            'pre-release' => ['3.1-beta'],
        ];
    }
}
