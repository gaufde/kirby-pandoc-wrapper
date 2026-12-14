<?php

namespace Gaufde\PandocWrapper\Tests;

use Exception;
use Gaufde\PandocWrapper\Pandoc;
use PHPUnit\Framework\TestCase;

/**
 * Checks the sandbox flag and the time, memory and input size limits
 * against a fake pandoc, so no real pandoc is needed.
 */
final class LimitsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pandoc-wrapper-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testRunsSandboxedWithMemoryLimit(): void
    {
        $pandoc = new Pandoc(binary: $this->fakePandoc('printf "%s\n" "$@"'));

        $this->assertSame(
            ['+RTS', '-M512M', '-RTS', '--sandbox', '--from=markdown', '--to=html'],
            explode("\n", trim($pandoc->convertString('*hi*', 'markdown', 'html')))
        );
    }

    public function testMemoryLimitCanBeTurnedOff(): void
    {
        $pandoc = new Pandoc(binary: $this->fakePandoc('printf "%s\n" "$@"'), memoryLimit: false);

        $this->assertSame(
            ['--sandbox', '--from=markdown', '--to=html'],
            explode("\n", trim($pandoc->convertString('*hi*', 'markdown', 'html')))
        );
    }

    public function testRejectsInvalidMemoryLimit(): void
    {
        $this->expectExceptionMessage('Invalid pandoc memory limit');
        new Pandoc(binary: $this->fakePandoc('true'), memoryLimit: '512M -RTS --lua-filter=x');
    }

    public function testKillsPandocAfterTimeout(): void
    {
        $pandoc = new Pandoc(binary: $this->fakePandoc('exec sleep 10'), timeout: 0.5);
        $start  = microtime(true);

        try {
            $pandoc->convertString('', 'markdown', 'html');
            $this->fail('No timeout');
        } catch (Exception $e) {
            $this->assertStringContainsString('longer than 0.5 seconds', $e->getMessage());
        }

        $this->assertLessThan(3, microtime(true) - $start);
    }

    public function testReadsOutputLargerThanOneChunk(): void
    {
        $pandoc = new Pandoc(binary: $this->fakePandoc('head -c 200000 /dev/zero'));

        $this->assertSame(200000, strlen($pandoc->convertString('', 'markdown', 'html')));
    }

    public function testRejectsOversizeString(): void
    {
        $pandoc = new Pandoc(binary: $this->fakePandoc('cat'), maxInputSize: 10);

        $this->assertSame('0123456789', $pandoc->convertString('0123456789', 'markdown', 'html'));
        $this->expectExceptionMessage('over the limit of 10 bytes');
        $pandoc->convertString('01234567890', 'markdown', 'html');
    }

    public function testRejectsOversizeFile(): void
    {
        $file = "{$this->dir}/input.md";
        file_put_contents($file, '01234567890');
        $pandoc = new Pandoc(binary: $this->fakePandoc('true'), maxInputSize: 10);

        $this->expectExceptionMessage('over the limit of 10 bytes');
        $pandoc->convertFile($file, 'markdown', 'html');
    }

    private function fakePandoc(string $body): string
    {
        $path = "{$this->dir}/pandoc";
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0755);
        return $path;
    }
}
