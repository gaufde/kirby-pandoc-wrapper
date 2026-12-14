<?php

namespace Gaufde\PandocWrapper\Tests;

use Exception;
use Gaufde\PandocWrapper\Pandoc;
use PHPUnit\Framework\TestCase;

/**
 * Checks the sandbox, the time, memory and input size limits, and error
 * reporting against a real pandoc.
 */
final class LimitsTest extends TestCase
{
    use RealPandoc;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pandoc-wrapper-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->dir = realpath($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testSandboxKeepsLocalFilesOutOfOutput(): void
    {
        file_put_contents("{$this->dir}/image.png", "\x89PNG\r\n\x1a\n");
        $pandoc = new Pandoc(binary: self::pandocBinary());

        $docx = $pandoc->convertString("![]({$this->dir}/image.png)", 'markdown', 'docx');

        $this->assertStringStartsWith('PK', $docx);
        $this->assertStringNotContainsString('word/media/', $docx);
    }

    public function testAppliesMemoryLimit(): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary(), memoryLimit: '2M');

        $this->expectExceptionMessage('Heap exhausted');
        $pandoc->convertString(self::bigMarkdown(), 'markdown', 'html');
    }

    public function testMemoryLimitCanBeTurnedOff(): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary(), memoryLimit: false);

        $this->assertStringContainsString('<strong>', $pandoc->convertString(self::bigMarkdown(), 'markdown', 'html'));
    }

    public function testRejectsInvalidMemoryLimit(): void
    {
        $this->expectExceptionMessage('Invalid pandoc memory limit');
        new Pandoc(binary: self::pandocBinary(), memoryLimit: '512M -RTS --lua-filter=x');
    }

    public function testKillsPandocAfterTimeout(): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary(), timeout: 0.1);
        $start  = microtime(true);

        try {
            $pandoc->convertString(self::bigMarkdown(8000), 'markdown', 'html');
            $this->fail('No timeout');
        } catch (Exception $e) {
            $this->assertStringContainsString('longer than 0.1 seconds', $e->getMessage());
        }

        $this->assertLessThan(1, microtime(true) - $start);
    }

    public function testReadsOutputLargerThanOneChunk(): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary());

        $html = $pandoc->convertString(self::bigMarkdown(), 'markdown', 'html');

        $this->assertGreaterThan(65536, strlen($html));
        $this->assertStringEndsWith("</p>\n", $html);
    }

    public function testRejectsOversizeString(): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary(), maxInputSize: 10);

        $this->assertSame("<p>0123456789</p>\n", $pandoc->convertString('0123456789', 'markdown', 'html'));
        $this->expectExceptionMessage('over the limit of 10 bytes');
        $pandoc->convertString('01234567890', 'markdown', 'html');
    }

    public function testRejectsOversizeFile(): void
    {
        $file = "{$this->dir}/input.md";
        file_put_contents($file, '01234567890');
        $pandoc = new Pandoc(binary: self::pandocBinary(), maxInputSize: 10);

        $this->expectExceptionMessage('over the limit of 10 bytes');
        $pandoc->convertFile($file, 'markdown', 'html');
    }

    public function testReportsFailureWithVersionAndStderr(): void
    {
        $pandoc  = new Pandoc(binary: self::pandocBinary());
        $version = $pandoc->version();

        $this->assertMatchesRegularExpression('/^\d+(\.\d+)+$/', (string)$version);

        try {
            $pandoc->convertString('not a zip file', 'docx', 'html');
            $this->fail('No failure');
        } catch (Exception $e) {
            $this->assertStringContainsString("using pandoc {$version} at " . self::pandocBinary(), $e->getMessage());
            $this->assertMatchesRegularExpression('/unpack docx/i', $e->getMessage());
        }
    }

    public function testVersionGivesUpAfterTimeout(): void
    {
        $pandoc = new Pandoc(binary: self::pandocBinary(), timeout: 0.000001);

        $this->assertNull($pandoc->version());
    }
}
