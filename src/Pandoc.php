<?php

namespace Gaufde\PandocWrapper;

use Exception;
use Kirby\Cms\App;

/**
 * @api
 */
class Pandoc
{
    public const int DEFAULT_TIMEOUT          = 30;
    public const string DEFAULT_MEMORY_LIMIT  = '512M';
    public const int DEFAULT_MAX_INPUT_SIZE   = 10 * 1024 * 1024;

    private string $binaryPath;
    private int|float|false $timeout;
    private string|false $memoryLimit;
    private int|false $maxInputSize;

    /**
     * Versions by binary path, kept for the rest of the process so that
     * several plugins checking the version start pandoc only once.
     *
     * @var array<string, string>
     */
    private static array $versions = [];

    /**
     * Binary resolution order:
     *  1. $binary argument, else the `gaufde.kirby-pandoc-wrapper.binary` Kirby option
     *  2. A binary previously installed by Installer into $installDir
     *     (default: the `gaufde.kirby-pandoc-wrapper.installDir` option, else {cache root}/pandoc)
     *  3. `pandoc` found on PATH
     *
     * Nothing is ever downloaded here; run `kirby pandoc:install` to
     * install the pinned release.
     *
     * Limits, each falling back to its Kirby option, then to the default;
     * false turns a limit off:
     *  - $timeout: seconds before pandoc is killed
     *  - $memoryLimit: pandoc's heap limit, passed as `+RTS -M<limit> -RTS`
     *  - $maxInputSize: largest input in bytes
     */
    public function __construct(
        ?string $binary = null,
        ?string $installDir = null,
        int|float|false|null $timeout = null,
        string|false|null $memoryLimit = null,
        int|false|null $maxInputSize = null,
    ) {
        $binary ??= self::kirbyOption('binary', 'a string', is_string(...));

        $this->timeout = $timeout
            ?? self::kirbyOption('timeout', 'a number or false', static fn ($value) => is_int($value) || is_float($value) || $value === false)
            ?? self::DEFAULT_TIMEOUT;
        $this->memoryLimit = $memoryLimit
            ?? self::kirbyOption('memoryLimit', 'a string or false', static fn ($value) => is_string($value) || $value === false)
            ?? self::DEFAULT_MEMORY_LIMIT;
        $this->maxInputSize = $maxInputSize
            ?? self::kirbyOption('maxInputSize', 'an integer or false', static fn ($value) => is_int($value) || $value === false)
            ?? self::DEFAULT_MAX_INPUT_SIZE;

        if ($this->memoryLimit !== false && !preg_match('/^\d+[kKmMgG]?$/', $this->memoryLimit)) {
            throw new Exception("Invalid pandoc memory limit: {$this->memoryLimit}");
        }

        // Only look up the default install dir when it's actually needed
        $this->binaryPath = $binary !== null
            ? $this->checkBinary($binary)
            : $this->resolveBinary($installDir ?? self::defaultInstallDir());
    }

    /**
     * Where the install command puts pandoc when inside a Kirby site.
     */
    public static function defaultInstallDir(): ?string
    {
        $kirby = self::kirby();

        if ($kirby === null) {
            return null;
        }

        $installDir = self::kirbyOption('installDir', 'a string', is_string(...));
        if ($installDir !== null) {
            return $installDir;
        }

        $cache = $kirby->root('cache');
        return $cache !== null ? $cache . '/pandoc' : null;
    }

    private function checkBinary(string $binary): string
    {
        if (!is_file($binary) || !is_executable($binary)) {
            throw new Exception("Configured pandoc binary is missing or not executable: {$binary}");
        }
        return $binary;
    }

    private function resolveBinary(?string $installDir): string
    {
        if ($installDir !== null) {
            $installer = new Installer($installDir);
            if ($installer->isInstalled()) {
                return $installer->binaryPath();
            }
        }

        $found = $this->findOnPath();
        if ($found !== null) {
            return $found;
        }

        throw new Exception(
            "Pandoc not found. Either install pandoc on the system, set the " .
            "'gaufde.kirby-pandoc-wrapper.binary' option to its path, or run `kirby pandoc:install` " .
            "to download pandoc " . Installer::VERSION . ($installDir !== null ? " into {$installDir}" : "") . "."
        );
    }

    /**
     * PATH is server configuration, and whoever controls it already
     * controls which programs run, so a binary found there is trusted.
     *
     * @psalm-taint-escape shell
     */
    private function findOnPath(): ?string
    {
        $dirs = explode(PATH_SEPARATOR, (string)getenv('PATH'));

        // php-fpm often runs with a minimal PATH; check common locations too
        array_push($dirs, '/usr/local/bin', '/usr/bin', '/opt/homebrew/bin');

        foreach (array_unique(array_filter($dirs)) as $dir) {
            $candidate = rtrim($dir, '/') . '/pandoc';
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function kirby(): ?App
    {
        return class_exists(App::class) ? App::instance(null, true) : null;
    }

    /**
     * A `gaufde.kirby-pandoc-wrapper.*` option, or null if it isn't set.
     * A value of the wrong type throws here, naming the option, rather
     * than as a TypeError somewhere further in.
     *
     * @param callable(mixed): bool $isValid
     */
    private static function kirbyOption(string $key, string $expected, callable $isValid): mixed
    {
        $value = self::kirby()?->option("gaufde.kirby-pandoc-wrapper.{$key}");

        if ($value !== null && !$isValid($value)) {
            throw new Exception(
                "The gaufde.kirby-pandoc-wrapper.{$key} option must be {$expected}, not " . get_debug_type($value) . "."
            );
        }

        return $value;
    }

    /**
     * Convert a file on disk from one Pandoc format to another.
     * Passing the file path directly avoids stdin pipe encoding issues.
     */
    public function convertFile(string $filePath, string $fromFormat, string $toFormat): string
    {
        $formatArgs = $this->formatArgs($fromFormat, $toFormat);

        // An absolute path can't start with "-" or "+", so pandoc and its
        // runtime never read it as an option such as --lua-filter or +RTS
        $path = realpath($filePath);
        $size = $path !== false ? @filesize($path) : false;
        if ($path === false || $size === false) {
            throw new Exception("Could not read pandoc input file: {$filePath}");
        }
        $this->checkInputSize($size);

        return $this->run([...$formatArgs, '--', $path]);
    }

    /**
     * Convert a raw string from one Pandoc format to another via stdin.
     */
    public function convertString(string $content, string $fromFormat, string $toFormat): string
    {
        $formatArgs = $this->formatArgs($fromFormat, $toFormat);
        $this->checkInputSize(strlen($content));

        return $this->run($formatArgs, $content);
    }

    public function getBinaryPath(): string
    {
        return $this->binaryPath;
    }

    /**
     * Version reported by `pandoc --version`, or null if it can't be determined.
     * A known version is cached per binary; an unknown one is retried next time.
     */
    public function version(): ?string
    {
        if (isset(self::$versions[$this->binaryPath])) {
            return self::$versions[$this->binaryPath];
        }

        // Under the same time limit as conversions, since a failed conversion calls this too
        try {
            [$code, $stdout] = $this->runProcess(['--version']);
        } catch (Exception) {
            return null;
        }

        if ($code !== 0 || !preg_match('/^pandoc ([\d.]+)/', $stdout, $matches)) {
            return null;
        }

        return self::$versions[$this->binaryPath] = $matches[1];
    }

    /**
     * Whether the binary is at least $minimum, like '3.1.2'. Missing parts
     * count as zero, so 3.9 meets 3.9.0. An unknown version counts as too old.
     */
    public function isAtLeast(string $minimum): bool
    {
        if (!preg_match('/^\d+(\.\d+)*$/', $minimum)) {
            throw new Exception("Invalid pandoc version: {$minimum}");
        }

        $version = $this->version();
        if ($version === null) {
            return false;
        }

        $actual = array_map('intval', explode('.', $version));
        $wanted = array_map('intval', explode('.', $minimum));

        for ($i = 0, $parts = max(count($actual), count($wanted)); $i < $parts; $i++) {
            $difference = ($actual[$i] ?? 0) <=> ($wanted[$i] ?? 0);
            if ($difference !== 0) {
                return $difference > 0;
            }
        }

        return true;
    }

    /**
     * Only built-in format names with optional extensions, like
     * markdown+smart-raw_html. Anything else could be a path to a custom
     * Lua reader or writer, which --sandbox doesn't restrict.
     *
     * @return string[]
     */
    private function formatArgs(string $fromFormat, string $toFormat): array
    {
        foreach ([$fromFormat, $toFormat] as $format) {
            if (!preg_match('/^[a-z0-9_]+([+-][a-z0-9_]+)*$/', $format)) {
                throw new Exception("Invalid pandoc format: {$format}");
            }
        }

        return ['--from=' . $fromFormat, '--to=' . $toFormat];
    }

    private function checkInputSize(int $size): void
    {
        if ($this->maxInputSize !== false && $size > $this->maxInputSize) {
            throw new Exception("Pandoc input is {$size} bytes, over the limit of {$this->maxInputSize} bytes.");
        }
    }

    /**
     * Runs pandoc with --sandbox, so readers and writers can't touch files
     * beyond the input or reach the network, under the memory and time limits.
     *
     * @param string[] $args
     */
    private function run(array $args, ?string $stdin = null): string
    {
        $args = ['--sandbox', ...$args];
        if ($this->memoryLimit !== false) {
            $args = ['+RTS', '-M' . $this->memoryLimit, '-RTS', ...$args];
        }

        [$returnCode, $stdout, $stderr] = $this->runProcess($args, $stdin);

        if ($returnCode !== 0) {
            // Only probe the version on failure, so successful conversions stay a single process
            $version = $this->version() ?? '(unknown version)';
            throw new Exception(
                "Pandoc conversion failed (exit {$returnCode}) using pandoc {$version} at {$this->binaryPath}; " .
                "this plugin is tested with pandoc " . Installer::VERSION . ": {$stderr}"
            );
        }

        return $stdout;
    }

    /**
     * Runs the pandoc binary with $args, killing it once the timeout passes.
     *
     * @param string[] $args
     * @return array{int, string, string} Exit code, stdout and stderr
     */
    private function runProcess(array $args, ?string $stdin = null): array
    {
        // Only stdout is a pipe: stdin and stderr go through temp files, so
        // pandoc can never block on a full pipe that we aren't reading.
        // Without input, stdin is /dev/null rather than PHP's own stdin.
        $stderrFile = tmpfile();
        if ($stderrFile === false) {
            throw new Exception("Could not create a temp file for pandoc's stderr.");
        }
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $stderrFile];

        if ($stdin !== null) {
            $stdinFile = tmpfile();
            if ($stdinFile === false || fwrite($stdinFile, $stdin) !== strlen($stdin)) {
                throw new Exception("Could not write pandoc input to a temp file.");
            }
            rewind($stdinFile);
            $descriptors[0] = $stdinFile;
        }

        // An array command runs pandoc without a shell, so killing the process kills pandoc
        $process = proc_open([$this->binaryPath, ...$args], $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new Exception("Failed to start pandoc process.");
        }

        $stdout   = '';
        $deadline = $this->timeout !== false ? microtime(true) + (float)$this->timeout : null;
        stream_set_blocking($pipes[1], false);

        while (!feof($pipes[1])) {
            $remaining = $deadline !== null ? $deadline - microtime(true) : null;

            if ($remaining !== null && $remaining <= 0) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                proc_close($process);
                throw new Exception("Pandoc took longer than {$this->timeout} seconds and was stopped.");
            }

            $read    = [$pipes[1]];
            $write   = $except = null;
            $seconds = $remaining === null ? null : (int)$remaining;
            $micros  = $remaining === null ? 0 : (int)(fmod($remaining, 1) * 1e6);

            // false means a signal interrupted the wait; the deadline still applies
            if (@stream_select($read, $write, $except, $seconds, $micros) > 0) {
                $stdout .= (string)fread($pipes[1], 65536);
            }
        }
        fclose($pipes[1]);

        $returnCode = proc_close($process);

        rewind($stderrFile);

        return [$returnCode, $stdout, (string)stream_get_contents($stderrFile)];
    }
}
