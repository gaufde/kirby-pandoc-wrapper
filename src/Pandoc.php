<?php

namespace Gaufde\PandocWrapper;

use Exception;

class Pandoc
{
    private string $binaryPath;

    public function __construct()
    {
        $this->binaryPath = $this->resolveBinary();
    }

    private function resolveBinary(): string
    {
        $binDir = dirname(__DIR__) . '/bin';

        $os = match (true) {
            stripos(PHP_OS_FAMILY, 'Darwin') !== false => 'darwin',
            stripos(PHP_OS_FAMILY, 'Linux') !== false  => 'linux',
            default => throw new Exception(
                "Unsupported OS family: " . PHP_OS_FAMILY
            ),
        };

        $arch = php_uname('m');
        $arch = match (true) {
            in_array($arch, ['x86_64', 'amd64'], true)  => 'amd64',
            in_array($arch, ['aarch64', 'arm64'], true)  => 'arm64',
            default => throw new Exception(
                "Unsupported CPU architecture: {$arch}"
            ),
        };

        $binary = "{$binDir}/pandoc-{$os}-{$arch}";

        if (!is_file($binary)) {
            throw new Exception(
                "Pandoc binary not found at: {$binary}. " .
                "Please install the correct pandoc build for your platform."
            );
        }

        if (!is_executable($binary)) {
            throw new Exception(
                "Pandoc binary is not executable: {$binary}. Run: chmod +x {$binary}"
            );
        }

        return $binary;
    }

    /**
     * Convert a file on disk from one Pandoc format to another.
     * Passing the file path directly avoids stdin pipe encoding issues.
     */
    public function convertFile(string $filePath, string $fromFormat, string $toFormat): string
    {
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $cmd = sprintf(
            '%s --from=%s --to=%s %s',
            escapeshellarg($this->binaryPath),
            escapeshellarg($fromFormat),
            escapeshellarg($toFormat),
            escapeshellarg($filePath)
        );

        $process = proc_open($cmd, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new Exception("Failed to start pandoc process.");
        }

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $returnCode = proc_close($process);

        if ($returnCode !== 0) {
            throw new Exception("Pandoc conversion failed (exit {$returnCode}): {$stderr}");
        }

        return $stdout;
    }

    /**
     * Convert a raw string from one Pandoc format to another via stdin.
     */
    public function convertString(string $content, string $fromFormat, string $toFormat): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $cmd = sprintf(
            '%s --from=%s --to=%s',
            escapeshellarg($this->binaryPath),
            escapeshellarg($fromFormat),
            escapeshellarg($toFormat)
        );

        $process = proc_open($cmd, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new Exception("Failed to start pandoc process.");
        }

        fwrite($pipes[0], $content);
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $returnCode = proc_close($process);

        if ($returnCode !== 0) {
            throw new Exception("Pandoc conversion failed (exit {$returnCode}): {$stderr}");
        }

        return $stdout;
    }

    public function getBinaryPath(): string
    {
        return $this->binaryPath;
    }
}
