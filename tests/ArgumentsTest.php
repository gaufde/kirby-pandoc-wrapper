<?php

namespace Gaufde\PandocWrapper\Tests;

use Gaufde\PandocWrapper\Pandoc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks against a real pandoc that input paths and formats can't smuggle
 * in options or Lua code.
 */
final class ArgumentsTest extends TestCase
{
    use RealPandoc;

    private string $dir;
    private string $cwd;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pandoc-wrapper-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->dir = realpath($this->dir);
        $this->cwd = getcwd();

        // Leaves a marker file if pandoc ever runs it
        file_put_contents("{$this->dir}/x.lua", implode("\n", [
            'io.open(' . var_export("{$this->dir}/lua-ran", true) . ', "w"):close()',
            'function Writer() return "" end',
        ]));
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[DataProvider('optionLikeFileNames')]
    public function testReadsOptionLikeFileNameAsInput(string $name): void
    {
        file_put_contents("{$this->dir}/{$name}", '# hi');
        chdir($this->dir);
        $pandoc = new Pandoc(binary: self::pandocBinary(), timeout: 5);

        $this->assertStringContainsString('>hi</h1>', $pandoc->convertFile($name, 'markdown', 'html'));
        $this->assertFileDoesNotExist("{$this->dir}/lua-ran");
        $this->assertFileDoesNotExist("{$this->dir}/x.html");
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
        $pandoc = new Pandoc(binary: self::pandocBinary());

        $this->expectExceptionMessage('Could not read pandoc input file');
        $pandoc->convertFile("{$this->dir}/missing.md", 'markdown', 'html');
    }

    #[DataProvider('validFormats')]
    public function testAcceptsFormatsWithExtensions(string $from, string $to, string $expected): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary());

        $this->assertSame($expected, $pandoc->convertString('"hi" <b>x</b>', $from, $to));
    }

    public static function validFormats(): array
    {
        return [
            'plain'      => ['markdown', 'html5', "<p>“hi” <b>x</b></p>\n"],
            'underscore' => ['commonmark_x', 'html', "<p>“hi” <b>x</b></p>\n"],
            'extensions' => ['markdown-smart-raw_html', 'html', "<p>\"hi\" &lt;b&gt;x&lt;/b&gt;</p>\n"],
        ];
    }

    #[DataProvider('invalidFormats')]
    public function testRejectsFormatsThatAreNotNames(string $format): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary());

        foreach ([[$format, 'html'], ['markdown', $format]] as [$from, $to]) {
            try {
                $pandoc->convertString('', $from, $to);
                $this->fail("Accepted format: {$format}");
            } catch (\Exception $e) {
                $this->assertStringContainsString('Invalid pandoc format', $e->getMessage());
            }
        }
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

    public function testNeverRunsLuaWriterGivenAsFormat(): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary());

        try {
            $pandoc->convertString('hi', 'markdown', "{$this->dir}/x.lua");
        } catch (\Exception) {
        }

        $this->assertFileDoesNotExist("{$this->dir}/lua-ran");
    }

    /**
     * The one test with a fake pandoc: given a file path, a real pandoc
     * never reads stdin, so only a script can show which stdin it got.
     */
    public function testFileConversionGetsEmptyStdin(): void
    {
        $file = "{$this->dir}/input.md";
        file_put_contents($file, '# hi');

        // Compares device and inode, with GNU stat first and BSD stat as the fallback
        $fake = "{$this->dir}/fake-pandoc";
        file_put_contents($fake, implode("\n", [
            '#!/bin/sh',
            'ino() { stat -L -c %d:%i "$1" 2>/dev/null || stat -L -f %d:%i "$1"; }',
            '[ "$(ino /dev/stdin)" = "$(ino /dev/null)" ] && echo devnull || echo other',
        ]));
        chmod($fake, 0755);
        $pandoc = new Pandoc(binary: $fake, timeout: 5);

        $this->assertSame('devnull', trim($pandoc->convertFile($file, 'markdown', 'html')));
    }
}
