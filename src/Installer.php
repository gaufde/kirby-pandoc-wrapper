<?php

namespace Gaufde\PandocWrapper;

use Exception;
use PharData;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Downloads a pinned, checksum-verified Pandoc release from GitHub into a
 * local directory. Only ever runs when explicitly invoked (CLI command,
 * Composer script, etc.) — never implicitly during a web request.
 */
class Installer
{
    public const VERSION = '3.9';

    /**
     * Release asset name and SHA-256 per platform, copied from
     * https://github.com/jgm/pandoc/releases/tag/3.9. Bump these together
     * with VERSION; never fetch them at runtime.
     */
    private const ASSETS = [
        'linux-amd64'  => ['pandoc-3.9-linux-amd64.tar.gz', '872a10c7ec29d5278831d855b11bd4ade0df4d5ec9a089a3197bc63a37eb4003'],
        'linux-arm64'  => ['pandoc-3.9-linux-arm64.tar.gz', 'e09b97d7313bd417a35bde6c747c458486ec84f696e1cfd0f8c527cd69c89433'],
        'darwin-amd64' => ['pandoc-3.9-x86_64-macOS.zip', 'f1dfb5a433976b131818c2e69db70bb46874604367e8923412a5c2fa673f2526'],
        'darwin-arm64' => ['pandoc-3.9-arm64-macOS.zip', '7d56ac6fe6fad0a7407bcd776aa142f61ca41838f286165f79d0584fa57b24d1'],
    ];

    private string $installDir;
    private string $platform;

    public function __construct(string $installDir)
    {
        $this->installDir = rtrim($installDir, '/');
        $this->platform   = self::platform();
    }

    /**
     * Detect the current platform as "{os}-{arch}", e.g. "darwin-arm64".
     */
    public static function platform(): string
    {
        $os = match (PHP_OS_FAMILY) {
            'Darwin' => 'darwin',
            'Linux'  => 'linux',
            default  => throw new Exception("Unsupported OS family: " . PHP_OS_FAMILY),
        };

        $arch = php_uname('m');
        $arch = match (true) {
            in_array($arch, ['x86_64', 'amd64'], true)  => 'amd64',
            in_array($arch, ['aarch64', 'arm64'], true) => 'arm64',
            default => throw new Exception("Unsupported CPU architecture: {$arch}"),
        };

        return "{$os}-{$arch}";
    }

    public function binaryPath(): string
    {
        return "{$this->installDir}/pandoc-" . self::VERSION . "-{$this->platform}/pandoc";
    }

    public function isInstalled(): bool
    {
        return is_file($this->binaryPath()) && is_executable($this->binaryPath());
    }

    /**
     * Download, verify and install the pinned Pandoc release.
     *
     * @param callable(string):void|null $log Receives progress messages.
     * @return string Absolute path to the installed binary.
     */
    public function install(bool $force = false, ?callable $log = null): string
    {
        $log ??= static function (string $message): void {};
        $target = $this->binaryPath();

        if (!$force && $this->isInstalled()) {
            $log("Pandoc " . self::VERSION . " already installed at {$target}");
            return $target;
        }

        $this->makeDir(dirname($target));

        $lock = fopen("{$this->installDir}/.install.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new Exception("Could not acquire install lock in {$this->installDir}");
        }

        // Keep the asset's file name so PharData can detect the archive type
        $workDir = "{$this->installDir}/.download-" . bin2hex(random_bytes(4));

        try {
            if (!$force && $this->isInstalled()) {
                return $target; // another process finished while we waited
            }

            [$asset, $sha256] = self::ASSETS[$this->platform];
            $url     = "https://github.com/jgm/pandoc/releases/download/" . self::VERSION . "/{$asset}";
            $archive = "{$workDir}/{$asset}";
            $this->makeDir($workDir);

            $log("Downloading {$url}");
            $this->fetch($url, $archive);

            $log("Verifying SHA-256 checksum");
            $actual = hash_file('sha256', $archive);
            if (!hash_equals($sha256, $actual)) {
                throw new Exception("Checksum mismatch for {$asset}: expected {$sha256}, got {$actual}");
            }

            $log("Extracting pandoc binary");
            $tmpBinary = "{$target}.tmp";
            $this->extractBinary($archive, $tmpBinary);
            chmod($tmpBinary, 0755);

            $version = $this->probeVersion($tmpBinary);
            if ($version !== self::VERSION) {
                @unlink($tmpBinary);
                throw new Exception(
                    "Installed binary reports version '{$version}', expected " . self::VERSION . ". " .
                    "The install directory may be mounted noexec."
                );
            }

            // Atomic on the same filesystem: no request ever sees a partial binary
            rename($tmpBinary, $target);
            $log("Installed pandoc {$version} at {$target}");

            return $target;
        } finally {
            $this->removeDir($workDir);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function fetch(string $url, string $destination): void
    {
        $handle = fopen($destination, 'wb');
        if ($handle === false) {
            throw new Exception("Could not open {$destination} for writing");
        }

        try {
            if (extension_loaded('curl')) {
                $curl = curl_init($url);
                curl_setopt_array($curl, [
                    CURLOPT_FILE           => $handle,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_FAILONERROR    => true,
                    CURLOPT_CONNECTTIMEOUT => 30,
                    CURLOPT_TIMEOUT        => 600,
                    CURLOPT_USERAGENT      => 'gaufde/kirby-pandoc-wrapper',
                ]);
                $ok    = curl_exec($curl);
                $error = curl_error($curl);

                if ($ok === false) {
                    throw new Exception("Download failed: {$error}");
                }
                return;
            }

            $context = stream_context_create(['http' => [
                'follow_location' => 1,
                'timeout'         => 600,
                'user_agent'      => 'gaufde/kirby-pandoc-wrapper',
            ]]);
            $source = @fopen($url, 'rb', false, $context);
            if ($source === false || stream_copy_to_stream($source, $handle) === false) {
                throw new Exception("Download failed: " . (error_get_last()['message'] ?? 'unknown error'));
            }
            fclose($source);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Copy the "<root>/bin/pandoc" entry out of a release archive.
     */
    private function extractBinary(string $archive, string $destination): void
    {
        if (str_ends_with($archive, '.zip')) {
            if (!class_exists(ZipArchive::class)) {
                throw new Exception("The zip PHP extension is required to install pandoc on macOS");
            }

            $zip = new ZipArchive();
            if ($zip->open($archive) !== true) {
                throw new Exception("Could not open {$archive}");
            }

            try {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if (preg_match('#^[^/]+/bin/pandoc$#', $name)) {
                        $this->copyStream($zip->getStream($name), $destination);
                        return;
                    }
                }
            } finally {
                $zip->close();
            }
        } else {
            if (!class_exists(PharData::class)) {
                throw new Exception("The phar PHP extension is required to install pandoc on Linux");
            }

            $iterator = new RecursiveIteratorIterator(new PharData($archive));
            foreach ($iterator as $file) {
                if (preg_match('#/[^/]+/bin/pandoc$#', $file->getPathname())) {
                    $this->copyStream(fopen($file->getPathname(), 'rb'), $destination);
                    return;
                }
            }
        }

        throw new Exception("No bin/pandoc entry found in {$archive}");
    }

    /**
     * @param resource|false $source
     */
    private function copyStream($source, string $destination): void
    {
        $target = fopen($destination, 'wb');
        if ($source === false || $target === false || stream_copy_to_stream($source, $target) === false) {
            throw new Exception("Could not write {$destination}");
        }
        fclose($source);
        fclose($target);
    }

    private function probeVersion(string $binary): ?string
    {
        $output = [];
        exec(escapeshellarg($binary) . ' --version 2>&1', $output, $code);

        if ($code !== 0 || !preg_match('/^pandoc ([\d.]+)/', $output[0] ?? '', $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new Exception("Could not create directory {$dir}");
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink("{$dir}/{$entry}");
            }
        }
        @rmdir($dir);
    }
}
