# Benchmark suite for SCSS/Sass compilers

![PHP](https://img.shields.io/badge/PHP-^8.3-blue.svg?style=flat)
[![Coverage Status](https://coveralls.io/repos/github/dragomano/scss-benchmark-utils/badge.svg?branch=main)](https://coveralls.io/github/dragomano/scss-benchmark-utils?branch=main)

[По-русски](README.ru.md)

---

## Installation

Requires PHP 8.3 or later within the PHP 8.x series.

```bash
composer require bugo/scss-benchmark-utils
```

## Usage examples

### OsDetector

Detects the current operating system:

```php
<?php

use Bugo\BenchmarkUtils\OsDetector;

$os = OsDetector::detect();
// Windows: "Windows 11 24H2 (Build 26100.2033)"
// Linux: "Linux 5.15.0-generic"
// macOS: "Darwin 23.0.0"
```

If the Windows version command is unavailable, fails, or returns an
unrecognized version, `OsDetector` uses the system name and release from
`php_uname()`.

### ScssGenerator

Generates complex SCSS code for benchmarking compilers.

The generator targets modern Sass implementations and includes
CSS Color 4 syntax such as `hwb()`, `lab()`, `lch()`, `oklab()`, `oklch()`, and `color()`
with spaces like `srgb`, `display-p3`, `rec2020`, and `xyz`.

```php
<?php

use Bugo\BenchmarkUtils\ScssGenerator;

// Generate with default parameters (100 classes, 3 nested levels)
$scss = ScssGenerator::generate();

// Generate with custom parameters
$scss = ScssGenerator::generate(
    numClasses: 500, // Number of classes to generate
    nestedLevels: 5  // Depth of nesting
);

// Save to file for benchmarking
file_put_contents('benchmark.scss', $scss);
```

`generate()` uses the compatible profile, including the global Sass functions
supported by scssphp 2.1. Use `generateModern()` with a compiler that supports
Sass modules, such as Dart Sass. Both methods take the same class count and
nesting depth.

```php
$scss = ScssGenerator::generateModern(numClasses: 100, nestedLevels: 3);
```

### BenchmarkRunner

Install the benchmark package and scssphp 2.1 in your project directory.
scssphp requires PHP's `ctype` and `mbstring` extensions.

```bash
composer require bugo/scss-benchmark-utils "scssphp/scssphp:2.1.*"
```

Save this example as `benchmark.php` next to `composer.json`.

```php
<?php

declare(strict_types=1);

use Bugo\BenchmarkUtils\BenchmarkRunner;
use Bugo\BenchmarkUtils\CompilationResult;
use Bugo\BenchmarkUtils\CompilerAdapterInterface;
use Bugo\BenchmarkUtils\ReportGenerator;
use Bugo\BenchmarkUtils\ScssGenerator;
use ScssPhp\ScssPhp\Compiler as ScssCompiler;
use ScssPhp\ScssPhp\OutputStyle;

require __DIR__ . '/vendor/autoload.php';

$sourceFile = __DIR__ . '/generated.scss';
$reportFile = __DIR__ . '/benchmark.md';

if (! is_file($sourceFile)) {
    $scss = ScssGenerator::generate(numClasses: 25, nestedLevels: 2);

    if (file_put_contents($sourceFile, $scss, LOCK_EX) !== strlen($scss)) {
        throw new RuntimeException("Could not write $sourceFile");
    }
}

if (! is_file($reportFile)) {
    $template = implode(PHP_EOL, [
        '# SCSS benchmark',
        '',
        '- **OS**: N/A',
        '- **PHP version**: N/A',
        '',
        ReportGenerator::formatTable([]),
    ]);

    if (file_put_contents($reportFile, $template, LOCK_EX) !== strlen($template)) {
        throw new RuntimeException("Could not write $reportFile");
    }
}

$runner = (new BenchmarkRunner())
    ->setSourceFile($sourceFile)
    ->setRuns(10)
    ->setWarmupRuns(2)
    ->setOutputDir(__DIR__)
    ->addCompiler('scssphp/scssphp', function (): CompilerAdapterInterface {
        $compiler = new ScssCompiler();
        $compiler->setOutputStyle(OutputStyle::COMPRESSED);

        return new class ($compiler) implements CompilerAdapterInterface {
            public function __construct(private readonly ScssCompiler $compiler) {}

            public function warmup(?string $code, ?string $sourceFile): void
            {
                $this->compile($code, $sourceFile, includeSourceMap: false);
            }

            public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
            {
                $result = $sourceFile !== null
                    ? $this->compiler->compileFile($sourceFile)
                    : $this->compiler->compileString($code ?? '');

                return new CompilationResult(
                    $result->getCss(),
                    $includeSourceMap ? $result->getSourceMap() : null,
                );
            }
        };
    });

$results = $runner->run();

echo ReportGenerator::formatTable($results);

ReportGenerator::updateMarkdownFile($reportFile, $results);
```

Run the script from the project directory.

```bash
php benchmark.php
```

The script writes `result-scssphp-scssphp.css` next to `benchmark.php`. On the
first run it also creates `generated.scss` and `benchmark.md`. Later runs reuse
the SCSS file and update the report.

`updateMarkdownFile()` replaces the first compiler timing table in an existing
Markdown report and refreshes the OS and PHP version bullets above it. It preserves
the rest of the document, including later tables and notes.

`BenchmarkRunner` now expects each compiler factory to return a `CompilerAdapterInterface`.
Legacy compilers with vendor-specific `compileString()` / `compileFile()` methods
are still supported through a deprecated compatibility bridge.
These methods must return a CSS string, which may be empty, or an object with
`getCss(): string` and an optional `getSourceMap(): ?string`. The runner reports
other return values as compiler errors.

Use at least one measured run with `setRuns()`. Zero is valid for `setWarmupRuns()`
and `setTrimCount()`. Invalid counts raise `InvalidArgumentException` when setting
the value. Trimming leaves at least one sample in each completed series.

#### Choosing a benchmark mode

- **Warm** is the default. `setMode(BenchmarkMode::Warm)` creates one compiler per
  series and warms it up before timing. Each sample measures one compilation.
- **Cold** uses `setMode(BenchmarkMode::Cold)` to create a fresh compiler per
  operation. Each sample includes creation, compilation and release. Any warmup
  operations use separate instances outside the timer. The factory must return
  a fresh instance on each call in this mode.

Import `Bugo\BenchmarkUtils\BenchmarkMode` to select a mode. Adapters that manage
resources can implement `CloseableCompilerAdapterInterface` to have the runner
call `close()` on release, including after a failed warmup or compilation.

These modes control compiler instance reuse. Configure any cache of compiled CSS
separately when comparing compilation speed.

#### Benchmarking with source maps

By default, `BenchmarkRunner` requests compilation with source maps disabled. Use
`setSourceMaps(true)` for a separate series with maps enabled. Configure each compiler
in its factory for the same mode, including warmup. For legacy compilers, the factory
controls generation and the runner's flag controls extraction from the result.

In map mode, the report includes a **Source map** column. When a compiler returns
maps, the runner saves the last CSS and its map after timing. For a compiler
configured to write its own map during the call, register it with
`addCompiler($name, $factory, writesSourceMap: true)`. That write is part of the
measured time, and the compiler is responsible for the map file. When a compiler
does not produce a map for every timed call, its time is reported as `N/A` in the
map series. When saving CSS without a replacement map, the runner discards the
previous `.css.map` it manages after publishing the CSS. If replacement fails,
the runner preserves the previous CSS and restores its map. Use separate output
directories to keep the artifacts from both series. If the map cannot be
restored, the error includes the path to its preserved copy.

#### Artifact saving and CSS stability

The runner saves the final CSS and any returned source map by default. Call
`setSaveArtifacts(false)` to skip runner writes and map cleanup. CSS size is
calculated from the returned string in either mode. An adapter configured to
write its own files can still do so during compilation.

Compiler names must produce distinct output paths when artifact saving is enabled.
The runner replaces `/` with `-` in filenames, so `acme/tool` and `acme-tool`
produce the same path. A collision raises `InvalidArgumentException` with both
compiler names and the shared path before any compiler is created.
On Windows, the check compares Unicode paths without regard to letter case.

Enable `setVerifyCssStability(true)` to check that every measured call for each
compiler returns the same CSS bytes. The SHA-256 comparison runs after stopping the
timer and skips warmups. On the first mismatch, the series reports an error,
keeps completed timing samples in the detailed result and skips saving its
artifacts. Compiler series are checked independently, and source map bytes may
vary between samples. This check is off by default.

#### Detailed timing statistics

Use `runDetailed()` on a configured runner to get individual timings and a
summary for each compiler.

```php
$results = $runner->runDetailed();
echo ReportGenerator::formatTable($results);
```

- `time` remains the trimmed mean in seconds, as in `run()`.
- `samplesSeconds` contains all completed timed calls in measurement order,
  excluding warmup.
- `statistics` contains `count`, `meanMs`, `medianMs`, `p95Ms` and
  `compilationsPerSecond`, calculated from the full series before trimming.
  For an even count, the median averages the two middle values. The p95 uses
  the nearest rank at `ceil(0.95 * count)` in the sorted series, starting at 1.
  Throughput is the reciprocal of the mean in seconds and is `null` for a zero mean.

Failed and unavailable series retain completed samples for diagnostics and have
`statistics = null`. The detailed table shows timing columns in milliseconds
with three decimal places. Use `Bugo\BenchmarkUtils\TimingStatistics::calculate()`
to calculate the same statistics for a separate series of timings in seconds.

#### Reading the PHP memory metric

The `memory` value is the increase in PHP-managed peak memory during the measured
series, in MiB. Its baseline is the PHP memory in use after warmup. Warm mode
therefore starts with the warmed compiler already in memory. Cold mode includes
creation and release as part of each measured call.

The runner releases the previous CSS and map before each measured call and saves
the final result after measuring memory. The metric excludes allocations in
native code outside PHP's allocator and in child processes such as Dart Sass.
Use it alongside the timing results as a PHP memory indicator.

#### Reporting benchmark conditions

Use `runReport()` on a configured runner to collect the measured results and
their conditions together. Pass the version and CSS output style for each
compiler by its registered name when those values are known.

```php
$report = $runner->runReport([
    'scssphp/scssphp' => [
        'version' => '2.1.0', // Use the version installed for this run.
        'outputStyle' => 'compressed',
    ],
]);

$markdown = ReportGenerator::formatReport($report);
file_put_contents(__DIR__ . '/benchmark-run.md', $markdown);
```

The report records the OS, PHP and JIT status, cold or warm mode, source map
setting, and the number of series, warmups, samples, operations and trimmed
samples. It records sizes in bytes and SHA-256 hashes for the supplied SCSS.
When both a file and a string are set, each is listed separately because the
adapter chooses which input it uses. The file fingerprint describes the entry
file after timing. Use the same input throughout the series. Imports are
outside the fingerprint.

Missing file contents and compiler metadata are shown as `N/A`. Each
`runReport()` call measures one series per compiler and returns its detailed
results under `results`. Use `formatTable()` when only the results table is needed.

The generated SCSS includes:

- Single-line comments (`//`) and multi-line comments (`/* */`)
- Important comments (`/*!`)
- Interpolated comments
- Variables with CSS functions (`abs()`, `round()`, `ceil()`, `floor()`)
- Custom functions (`@function`)
- Mixins (`@mixin`, `@include`)
- Conditional statements (`@if`, `@else`)
- Loops (`@for`, `@while`)
- Color manipulation functions (`lighten()`, `darken()`, `saturate()`, `desaturate()`, `mix()`)
- Modern CSS Color 4 spaces (`rgb`, `hsl`, `hwb`, `lab`, `lch`, `oklab`, `oklch`,
  `color(srgb ...)`, `color(display-p3 ...)`, `color(rec2020 ...)`, `color(xyz ...)`)
- CSS comparison functions (`min()`, `max()`, `clamp()`)
- Nested selectors with `&` parent selector
