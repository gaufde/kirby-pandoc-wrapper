<?php

namespace Gaufde\PandocWrapper;

use Exception;
use Kirby\Cms\App;

class Pandoc
{
    private string $binaryPath;

    /**
     * Binary resolution order:
     *  1. $binary argument, else the `gaufde.kirby-pandoc-wrapper.binary` Kirby option
     *  2. A binary previously installed by Installer into $installDir
     *     (default: the `gaufde.kirby-pandoc-wrapper.installDir` option, else {cache root}/pandoc)
     *  3. `pandoc` found on PATH
     *
     * Nothing is ever downloaded here; run `kirby pandoc:install` to
     * install the pinned release.
     */
    public function __construct(?string $binary = null, ?string $installDir = null)
    {
        $binary ??= self::kirbyOption('binary');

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

        return self::kirbyOption('installDir') ?? $kirby->root('cache') . '/pandoc';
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

        if ($found = $this->findOnPath()) {
            return $found;
        }

        throw new Exception(
            "Pandoc not found. Either install pandoc on the system, set the " .
            "'gaufde.kirby-pandoc-wrapper.binary' option to its path, or run `kirby pandoc:install` " .
            "to download pandoc " . Installer::VERSION . ($installDir !== null ? " into {$installDir}" : "") . "."
        );
    }

    private function findOnPath(): ?string
    {
        $dirs = explode(PATH_SEPARATOR, getenv('PATH') ?: '');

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

    private static function kirbyOption(string $key): ?string
    {
        return self::kirby()?->option("gaufde.kirby-pandoc-wrapper.{$key}");
    }

    /**
     * Convert a file on disk from one Pandoc format to another.
     * Passing the file path directly avoids stdin pipe encoding issues.
     */
    public function convertFile(string $filePath, string $fromFormat, string $toFormat): string
    {
        return $this->run([
            '--from=' . $fromFormat,
            '--to=' . $toFormat,
            $filePath,
        ]);
    }

    /**
     * Convert a raw string from one Pandoc format to another via stdin.
     */
    public function convertString(string $content, string $fromFormat, string $toFormat): string
    {
        return $this->run([
            '--from=' . $fromFormat,
            '--to=' . $toFormat,
        ], $content);
    }

    public function getBinaryPath(): string
    {
        return $this->binaryPath;
    }

    /**
     * Version reported by `pandoc --version`, or null if it can't be determined.
     */
    public function version(): ?string
    {
        $output = [];
        exec(escapeshellarg($this->binaryPath) . ' --version 2>&1', $output, $code);

        if ($code !== 0 || !preg_match('/^pandoc ([\d.]+)/', $output[0] ?? '', $matches)) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @param string[] $args
     */
    private function run(array $args, ?string $stdin = null): string
    {
        // Only stdout is a pipe: stdin and stderr go through temp files, so
        // pandoc can never block on a full pipe that we aren't reading
        $stderrFile = tmpfile();
        if ($stderrFile === false) {
            throw new Exception("Could not create a temp file for pandoc's stderr.");
        }
        $descriptors = [1 => ['pipe', 'w'], 2 => $stderrFile];

        if ($stdin !== null) {
            $stdinFile = tmpfile();
            if ($stdinFile === false || fwrite($stdinFile, $stdin) !== strlen($stdin)) {
                throw new Exception("Could not write pandoc input to a temp file.");
            }
            rewind($stdinFile);
            $descriptors[0] = $stdinFile;
        }

        $cmd = implode(' ', array_map('escapeshellarg', [$this->binaryPath, ...$args]));

        $process = proc_open($cmd, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new Exception("Failed to start pandoc process.");
        }

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $returnCode = proc_close($process);

        rewind($stderrFile);
        $stderr = stream_get_contents($stderrFile);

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
}
