# Kirby Pandoc Wrapper

> [!WARNING]
> This package is in beta and not yet stable. Its API, options and behavior may change in breaking ways between releases until 1.0.

A small PHP wrapper around the [Pandoc](https://pandoc.org) binary. It finds a Pandoc executable on the server and runs conversions through it.

The package does **not** bundle Pandoc. Pandoc either comes from the system, from a path you configure, or from an explicit install command that fetches a pinned, checksum-verified release.

## Requirements

- PHP 8.3 to 8.6
- `proc_open` enabled (used to run Pandoc)
- macOS or Linux, on x86_64 or arm64
- Pandoc 2.15 or newer (for `--sandbox`), built with RTS options enabled unless the memory limit is turned off

## Installation

```sh
composer require gaufde/kirby-pandoc-wrapper
```

## Getting Pandoc onto the server

The wrapper looks for Pandoc in this order and uses the first one it finds:

1. **A configured path** — the `gaufde.kirby-pandoc-wrapper.binary` option (or the `$binary` constructor argument).
2. **A Pandoc installed by the install command** — in the install directory (see [Options](#options)).
3. **A system Pandoc** — `pandoc` on `PATH`, plus `/usr/local/bin`, `/usr/bin` and `/opt/homebrew/bin` (php-fpm often runs with a minimal `PATH`).

If none is found, conversions throw an exception explaining these three options.

### Option A: use a system Pandoc

Install Pandoc with your package manager (`brew install pandoc`, `apt install pandoc`, …) or point the wrapper at an existing binary:

```php
// site/config/config.php
return [
    'gaufde.kirby-pandoc-wrapper.binary' => '/opt/pandoc/bin/pandoc',
];
```

### Option B: run the install command

With the [Kirby CLI](https://github.com/getkirby/cli):

```sh
kirby pandoc:install
```

This downloads Pandoc 3.14 for the current platform from the [official GitHub release](https://github.com/jgm/pandoc/releases/tag/3.14), verifies its SHA-256 checksum against the value pinned in this package, checks that it runs, and installs it into `{cache root}/pandoc`. Run it once per server, e.g. as a deploy step.

| Flag | Description |
| --- | --- |
| `--dir`, `-d` | Install somewhere other than the configured install directory |
| `--force`, `-f` | Re-download even if Pandoc 3.14 is already installed |

Running it again is safe: it does nothing if the pinned version is already installed.

Without the Kirby CLI, run the installer directly from your project root. The directory must match the install directory the wrapper looks in (your site's cache root + `/pandoc` by default):

```sh
php -r 'require "vendor/autoload.php"; (new Gaufde\PandocWrapper\Installer("site/cache/pandoc"))->install();'
```

The installer needs a `tar` command (standard on Linux and macOS), PHP's `exec()` (also needed to run Pandoc itself), and outbound HTTPS access to GitHub. `curl` is used when available.

## Options

| Option | Default | Description |
| --- | --- | --- |
| `gaufde.kirby-pandoc-wrapper.binary` | `null` | Absolute path to a Pandoc executable. Takes precedence over everything else. |
| `gaufde.kirby-pandoc-wrapper.installDir` | `{cache root}/pandoc` | Where `pandoc:install` puts Pandoc and where the wrapper looks for it. |
| `gaufde.kirby-pandoc-wrapper.timeout` | `30` | Seconds a conversion may run before Pandoc is killed. `false` turns it off. |
| `gaufde.kirby-pandoc-wrapper.memoryLimit` | `'512M'` | Pandoc's heap limit, passed as `+RTS -M512M -RTS`. `false` turns it off. |
| `gaufde.kirby-pandoc-wrapper.maxInputSize` | `10485760` (10 MB) | Largest input in bytes; bigger inputs throw before Pandoc starts. `false` turns it off. |

An option of the wrong type, such as a timeout given as a string, throws an exception naming the option.

## Security

Pandoc always runs with [`--sandbox`](https://pandoc.org/MANUAL.html#option--sandbox): readers and writers can read only the input file, never other files on the server or the network. An image like `![](/etc/passwd)` is not embedded in a `docx` output, for example.

The time, memory and input size limits above guard against inputs that make Pandoc run for a long time or use a lot of memory. They follow the recommendations in Pandoc's [note on security](https://pandoc.org/MANUAL.html#a-note-on-security). Formats must be Pandoc's built-in format names, optionally with extensions such as `markdown+smart-raw_html`. Custom Lua readers and writers are rejected, because they can run any code.

Error messages include server details (see [Usage](#usage)), so log them rather than showing them to visitors. Pandoc copies raw HTML from the input into HTML output, and keeps links such as `javascript:` URLs. Before showing HTML converted from untrusted input, run it through an HTML sanitizer. Disabling the `raw_html` extension alone isn't enough.

## Usage

```php
use Gaufde\PandocWrapper\Pandoc;

$pandoc = new Pandoc();

// Convert a file on disk
$json = $pandoc->convertFile('/path/to/references.bib', 'bibtex', 'csljson');

// Convert a string via stdin
$html = $pandoc->convertString('*Hello*', 'markdown', 'html');

// Which binary is being used, and its version (null if it can't be determined)
$pandoc->getBinaryPath();
$pandoc->version();

// Whether the binary is at least a given version; false if the version is unknown
$pandoc->isAtLeast('3.1.2');
```

If your plugin needs a newer Pandoc than 2.15, check with `isAtLeast()` right before converting rather than on every request. The version is looked up once per binary and kept for the rest of the request, so several plugins checking it start Pandoc only once.

Outside Kirby, pass the binary or install directory explicitly:

```php
$pandoc = new Pandoc(binary: '/usr/local/bin/pandoc');
$pandoc = new Pandoc(installDir: '/var/lib/myapp/pandoc');
```

The limits can be passed the same way, and take precedence over the options:

```php
$pandoc = new Pandoc(timeout: 60, memoryLimit: '1G', maxInputSize: false);
```

Both methods throw an `Exception` if a format is invalid, the input is too large, or the conversion fails or times out. The message includes Pandoc's stderr output, plus the path and version of the binary that was used.

## For plugin authors

Require the package and load your plugin's `vendor/autoload.php` (or rely on the site's Composer autoloader). The package registers itself as the Kirby plugin `gaufde/kirby-pandoc-wrapper`, which provides the `pandoc:install` command, so there is nothing to register in your plugin's `index.php`. The options above are read straight from the site's config.

The package registers itself only once, even when several plugins bundle their own copy, and does nothing when used outside Kirby.

Don't use the wrapper's classes while plugins are still loading (e.g. at the top level of your `index.php`) or in a `system.loadPlugins:after` hook, which may run before the wrapper picks the newest copy. Use them in other hooks, routes, commands and so on.

### Several plugins with different versions

PHP can load only one copy of a class per request, so when several plugins bundle the wrapper in their own `vendor/`, all of them share one copy:

- **Composer installs** (plugins required from the site's `composer.json`) have only one copy. Composer picks a version that satisfies every plugin, or fails at install time. Recommend this to your users.
- **Bundled copies** (zip downloads, Git submodules): once all plugins are loaded, the wrapper picks the newest bundled copy and loads every wrapper class from it. Branch installs such as `dev-main` count as older than any release, while branch aliases such as `0.1.x-dev` count as newer than every `0.1` release. If a wrapper class was already loaded before that point, every other class comes from that same copy instead.

Because an older plugin may end up running on a newer wrapper, the wrapper keeps its public API backwards compatible within a release series: new releases only add features. A breaking change will ship under a new namespace and plugin name, so both versions can run side by side.

Point your users at the [Getting Pandoc onto the server](#getting-pandoc-onto-the-server) section of this README, and consider adding `"getkirby/cli": "Run kirby pandoc:install"` to your plugin's `suggest`.

## Troubleshooting

**"Pandoc not found"** — none of the three sources above produced a binary. Install Pandoc, set `gaufde.kirby-pandoc-wrapper.binary`, or run `kirby pandoc:install`.

**Works on the CLI but not in the browser** — the web server user (e.g. `www-data`) must be able to read and execute the installed binary. Run the install command as that user, or fix permissions on the install directory.

**"Extracted pandoc binary doesn't run"** — the install directory is probably on a filesystem mounted `noexec`. Use `--dir` and the `installDir` option to install somewhere executable.

**Shared hosting without shell access** — ask your host to install Pandoc, or upload a Pandoc binary for your server's platform and set `gaufde.kirby-pandoc-wrapper.binary` to its path.

## Development

```sh
composer install
composer test
composer analyse
```

The tests run against a real Pandoc: the one in the `PANDOC_BINARY` environment variable, or else the one the wrapper finds. Without one, they're skipped. They also need the `composer` command on your `PATH`. Don't optimize the root autoloader (`composer dump-autoload -o`), or some tests will fail.

## License

This wrapper is MIT licensed.

Pandoc itself is © John MacFarlane and licensed under the [GPL-2.0-or-later](https://github.com/jgm/pandoc/blob/main/COPYRIGHT). This package does not distribute Pandoc; the install command downloads it directly from the official Pandoc releases.
