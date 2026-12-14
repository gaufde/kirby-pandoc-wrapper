<?php

namespace Gaufde\PandocWrapper\Tests;

use Gaufde\PandocWrapper\Pandoc;
use Kirby\Cms\App;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks against a real pandoc that Kirby options are used, and that
 * options of the wrong type fail with a message naming the option.
 */
final class OptionsTest extends TestCase
{
    use RealPandoc;

    private string $dir;

    public static function setUpBeforeClass(): void
    {
        // Whoops would replace PHPUnit's error handlers
        App::$enableWhoops = false;
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pandoc-wrapper-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        App::destroy();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testUsesBinaryAndInputSizeOptions(): void
    {
        $this->kirby(['binary' => self::pandocBinary(), 'maxInputSize' => 3]);
        $pandoc = new Pandoc();

        $this->assertSame(self::pandocBinary(), $pandoc->getBinaryPath());
        $this->assertSame("<p>abc</p>\n", $pandoc->convertString('abc', 'markdown', 'html'));
        $this->expectExceptionMessage('over the limit of 3 bytes');
        $pandoc->convertString('abcd', 'markdown', 'html');
    }

    public function testUsesMemoryLimitOption(): void
    {
        $this->kirby(['binary' => self::pandocBinary(), 'memoryLimit' => '2M']);

        $this->expectExceptionMessage('Heap exhausted');
        (new Pandoc())->convertString(self::bigMarkdown(), 'markdown', 'html');
    }

    public function testUsesTimeoutOption(): void
    {
        $this->kirby(['binary' => self::pandocBinary(), 'timeout' => 0.1]);

        $this->expectExceptionMessage('longer than 0.1 seconds');
        (new Pandoc())->convertString(self::bigMarkdown(8000), 'markdown', 'html');
    }

    public function testUsesInstallDirOption(): void
    {
        $this->kirby(['installDir' => "{$this->dir}/install"]);

        $this->assertSame("{$this->dir}/install", Pandoc::defaultInstallDir());
    }

    public function testDefaultInstallDirIsInCacheRoot(): void
    {
        $this->kirby([]);

        $this->assertSame("{$this->dir}/site/cache/pandoc", Pandoc::defaultInstallDir());
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsOptionsOfTheWrongType(string $key, mixed $value, string $message): void
    {
        $this->kirby(['binary' => self::pandocBinary(), $key => $value]);

        $this->expectExceptionMessage($message);
        new Pandoc();
    }

    public static function invalidOptions(): array
    {
        return [
            'timeout'      => ['timeout', '30', 'gaufde.kirby-pandoc-wrapper.timeout option must be a number or false, not string'],
            'memoryLimit'  => ['memoryLimit', 512, 'gaufde.kirby-pandoc-wrapper.memoryLimit option must be a string or false, not int'],
            'maxInputSize' => ['maxInputSize', true, 'gaufde.kirby-pandoc-wrapper.maxInputSize option must be an integer or false, not bool'],
            'binary'       => ['binary', ['pandoc'], 'gaufde.kirby-pandoc-wrapper.binary option must be a string, not array'],
        ];
    }

    public function testRejectsInstallDirOfTheWrongType(): void
    {
        $this->kirby(['installDir' => false]);

        $this->expectExceptionMessage('gaufde.kirby-pandoc-wrapper.installDir option must be a string, not bool');
        Pandoc::defaultInstallDir();
    }

    /**
     * @param array<string, mixed> $options Without the plugin prefix
     */
    private function kirby(array $options): void
    {
        $prefixed = [];
        foreach ($options as $key => $value) {
            $prefixed["gaufde.kirby-pandoc-wrapper.{$key}"] = $value;
        }

        new App([
            'roots'   => ['index' => $this->dir, 'site' => "{$this->dir}/site"],
            'options' => $prefixed,
        ]);
    }
}
