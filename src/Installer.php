<?php

namespace Gaufde\PandocWrapper;

use Exception;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Downloads a pinned, checksum-verified Pandoc release from GitHub into a
 * local directory. Only ever runs when explicitly invoked (CLI command,
 * Composer script, etc.) — never implicitly during a web request.
 *
 * @api
 */
class Installer
{
    public const string VERSION = '3.14';

    /**
     * Release asset name and SHA-256 per platform, copied from
     * https://github.com/jgm/pandoc/releases/tag/3.14. Bump these together
     * with VERSION; never fetch them at runtime.
     */
    private const array ASSETS = [
        'linux-amd64'  => ['pandoc-3.14-linux-amd64.tar.gz', 'c5f4720cdefb3f7bdc5d07202ef579feef0d1370773c873804dd8fdaa8c4f1b8'],
        'linux-arm64'  => ['pandoc-3.14-linux-arm64.tar.gz', 'c692f3d78a415741bbbac4cdbbbe26fa7edca1f43d2301b982fbf4009cc8cf7f'],
        'darwin-amd64' => ['pandoc-3.14-x86_64-macOS.zip', '891708579061e7b1c1a6ce0df30ebb3cb2b6d0ca045ed3c8554ab830c1e0c270'],
        'darwin-arm64' => ['pandoc-3.14-arm64-macOS.zip', '58d6593884fec9d4424b641b92503c316d9c36decb2891ff8d73ae74dd3b6304'],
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

        // Inside installDir so the final rename() stays on one filesystem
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
            if ($actual === false) {
                throw new Exception("Could not read downloaded archive {$archive}");
            }
            if (!hash_equals($sha256, $actual)) {
                throw new Exception("Checksum mismatch for {$asset}: expected {$sha256}, got {$actual}");
            }

            $log("Extracting pandoc binary");
            $binary = $this->extractBinary($archive, $workDir);
            chmod($binary, 0755);

            // A binary Pandoc rejects (e.g. on a noexec mount) or that can't run reports no version
            try {
                $version = (new Pandoc(binary: $binary))->version();
            } catch (Exception) {
                $version = null;
            }
            if ($version === null) {
                throw new Exception(
                    "Extracted pandoc binary doesn't run. The install directory may be mounted noexec."
                );
            }
            if ($version !== self::VERSION) {
                throw new Exception(
                    "Extracted pandoc binary reports version {$version}, expected " . self::VERSION . "."
                );
            }

            // Atomic on the same filesystem: no request ever sees a partial binary
            if (!@rename($binary, $target)) {
                throw new Exception(
                    "Could not install pandoc binary at {$target}: " . (error_get_last()['message'] ?? 'unknown error')
                );
            }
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
                if ($curl === false) {
                    throw new Exception("Could not initialize curl for {$url}");
                }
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
     * Unpack a release archive into $dir and return the path of its
     * "<root>/bin/pandoc". `tar` handles both release formats: Linux tar
     * auto-detects gzip, and macOS's bsdtar also reads zip.
     */
    private function extractBinary(string $archive, string $dir): string
    {
        $output = [];
        exec('tar -xf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($dir) . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new Exception("Could not extract {$archive}: " . implode("\n", $output));
        }

        $matches = glob("{$dir}/*/bin/pandoc");
        if ($matches === false || $matches === []) {
            throw new Exception("No bin/pandoc entry found in {$archive}");
        }

        return $matches[0];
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
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }
}
