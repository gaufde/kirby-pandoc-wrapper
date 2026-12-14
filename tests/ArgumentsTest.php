<?php

namespace Gaufde\PandocWrapper\Tests;

use Gaufde\PandocWrapper\Pandoc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks that input paths and formats can't smuggle options into pandoc,
 * against a fake pandoc that prints the arguments it gets.
 */
final class ArgumentsTest extends TestCase
{
    private string $dir;
    private string $cwd;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pandoc-wrapper-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->dir = realpath($this->dir);
        $this->cwd = getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[DataProvider('optionLikeFileNames')]
    public function testPassesFileAsAbsolutePathAfterDoubleDash(string $name): void
    {
        file_put_contents("{$this->dir}/{$name}", '# hi');
        chdir($this->dir);
        $pandoc = new Pandoc(binary: $this->fakePandoc('printf "%s\n" "$@"'));

        $this->assertSame(
            ['+RTS', '-M512M', '-RTS', '--sandbox', '--from=markdown', '--to=html', '--', "{$this->dir}/{$name}"],
            explode("\n", trim($pandoc->convertFile($name, 'markdown', 'html')))
        );
    }

    public static function optionLikeFileNames(): array
    {
        return [
            'lua filter' => ['--lua-filter=x.lua'],
            'output'     => ['--output=x.html'],
            'rts'        => ['+RTS'],
        ];
    }

    public function testRejectsMissingFile(): void
    {
        $pandoc = new Pandoc(binary: $this->fakePandoc('true'));

        $this->expectExceptionMessage('Could not read pandoc input file');
        $pandoc->convertFile("{$this->dir}/missing.md", 'markdown', 'html');
    }

    #[DataProvider('validFormats')]
    public function testAcceptsFormatsWithExtensions(string $format): void
    {
        $pandoc = new Pandoc(binary: $this->fakePandoc('printf "%s\n" "$@"'));

        $this->assertContains(
            "--to={$format}",
            explode("\n", trim($pandoc->convertString('', 'markdown', $format)))
        );
    }

    public static function validFormats(): array
    {
        return [
            'plain'      => ['html5'],
            'underscore' => ['commonmark_x'],
            'extensions' => ['markdown+smart-raw_html'],
        ];
    }

    #[DataProvider('invalidFormats')]
    public function testRejectsFormatsThatAreNotNames(string $format): void
    {
        $ran    = "{$this->dir}/ran";
        $pandoc = new Pandoc(binary: $this->fakePandoc('touch ' . escapeshellarg($ran)));

        foreach ([[$format, 'html'], ['markdown', $format]] as [$from, $to]) {
            try {
                $pandoc->convertString('', $from, $to);
                $this->fail("Accepted format: {$format}");
            } catch (\Exception $e) {
                $this->assertStringContainsString('Invalid pandoc format', $e->getMessage());
            }
        }

        $this->assertFileDoesNotExist($ran);
    }

    public static function invalidFormats(): array
    {
        return [
            'empty'          => [''],
            'lua file'       => ['writer.lua'],
            'absolute path'  => ['/tmp/writer.lua'],
            'relative path'  => ['../writer'],
            'extra option'   => ['html --lua-filter=x.lua'],
            'trailing sign'  => ['markdown+'],
            'uppercase'      => ['HTML'],
        ];
    }

    public function testFileConversionGetsEmptyStdin(): void
    {
        $file = "{$this->dir}/input.md";
        file_put_contents($file, '# hi');

        // Compares device and inode, with GNU stat first and BSD stat as the fallback
        $pandoc = new Pandoc(binary: $this->fakePandoc(implode("\n", [
            'ino() { stat -L -c %d:%i "$1" 2>/dev/null || stat -L -f %d:%i "$1"; }',
            '[ "$(ino /dev/stdin)" = "$(ino /dev/null)" ] && echo devnull || echo other',
        ])), timeout: 5);

        $this->assertSame('devnull', trim($pandoc->convertFile($file, 'markdown', 'html')));
    }

    private function fakePandoc(string $body): string
    {
        $path = "{$this->dir}/pandoc";
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0755);
        return $path;
    }
}
