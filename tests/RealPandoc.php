<?php

namespace Gaufde\PandocWrapper\Tests;

use Exception;
use Gaufde\PandocWrapper\Pandoc;

/**
 * Runs tests against a real pandoc: $PANDOC_BINARY if set, else the one
 * the wrapper finds on its own. Tests are skipped without one, so CI runs
 * PHPUnit with --fail-on-skipped.
 */
trait RealPandoc
{
    private static function pandocBinary(): string
    {
        $binary = getenv('PANDOC_BINARY');
        if ($binary !== false && $binary !== '') {
            return $binary;
        }

        try {
            return (new Pandoc())->getBinaryPath();
        } catch (Exception) {
            self::markTestSkipped('No pandoc found; install it or set PANDOC_BINARY.');
        }
    }

    /**
     * Markdown that takes pandoc a noticeable time and memory to convert,
     * and produces output much larger than one read chunk.
     */
    private static function bigMarkdown(int $paragraphs = 2000): string
    {
        return "# Big\n\n" . str_repeat(str_repeat('word *em* **strong** ', 10) . "\n\n", $paragraphs);
    }
}
