<?php

declare(strict_types=1);

use Bugo\BenchmarkUtils\ReportGenerator;
use Bugo\BenchmarkUtils\BenchmarkRunner;
use Bugo\BenchmarkUtils\MarkdownFileFailures;
use Bugo\BenchmarkUtils\OsDetector;

require_once __DIR__ . '/../MarkdownFileFailures.php';

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/benchmark_report_test_' . uniqid();

    mkdir($this->tempDir, 0755, true);
});

afterEach(function () {
    recursiveDelete($this->tempDir);
});

describe('ReportGenerator', function () {
    describe('formatReport()', function () {
        test('renders environment, input fingerprint, compiler metadata and detailed results', function (?bool $jit, string $expectedJit) {
            $code = '.example { color: red; }';

            $report = (new BenchmarkRunner())
                ->setSourceMaps(true)
                ->setCode($code)
                ->setRuns(2)
                ->setWarmupRuns(0)
                ->setOutputDir($this->tempDir)
                ->addCompiler('test/compiler', fn() => new class {
                    public function compileString(string $code): string
                    {
                        return $code;
                    }
                })
                ->runReport(['test/compiler' => ['version' => '2.1.0', 'outputStyle' => "compressed|custom\nprofile"]]);

            $report['conditions']['jitActive'] = $jit;
            $report['conditions']['jitSetting'] = $jit === null ? null : 'tracing';

            $markdown = ReportGenerator::formatReport($report);

            expect($markdown)
                ->toContain('## Run conditions', '## Results')
                ->toContain('| PHP version | ' . PHP_VERSION . ' |')
                ->toContain("| JIT active | $expectedJit |")
                ->toContain('| opcache.jit setting | ' . ($jit === null ? 'N/A' : 'tracing') . ' |')
                ->toContain('| Benchmark mode | warm |', '| Source maps requested | Yes |')
                ->toContain('| Memory metric | Increase in PHP-managed peak memory above usage after warmup (MiB). Child-process memory is excluded. |')
                ->toContain('| Planned trim per end | 0 |', '| Operations per sample | 1 |')
                ->toContain('| string | N/A | ' . strlen($code) . ' | ' . hash('sha256', $code) . ' |')
                ->toContain('| test/compiler | 2.1.0 | compressed\\|custom profile |')
                ->toContain('| Compiler | Trimmed mean (ms) |', '| Unavailable |');
        })->with([[true, 'On'], [false, 'Off'], [null, 'Unknown']]);

        test('labels omitted input and compiler metadata', function () {
            $report = (new BenchmarkRunner())
                ->setRuns(1)
                ->setWarmupRuns(0)
                ->setOutputDir($this->tempDir)
                ->addCompiler('test/compiler', fn() => new class {
                    public function compileString(string $code): string
                    {
                        return $code;
                    }
                })
                ->runReport();

            expect(ReportGenerator::formatReport($report))
                ->toContain('| Not provided | N/A | N/A | N/A |', '| test/compiler | N/A | N/A |');
        });
    });

    describe('formatTable()', function () {
        test('formats numeric results correctly', function () {
            $results = [
                'test/compiler-a' => [
                    'time'   => 0.1234,
                    'size'   => 45.67,
                    'memory' => 1.23,
                ],
                'test/compiler-b' => [
                    'time'   => 0.5678,
                    'size'   => 89.01,
                    'memory' => 2.34,
                ],
            ];

            $table = ReportGenerator::formatTable($results);

            expect($table)->toContain('| Compiler | Time (sec) | CSS Size (KB) | PHP peak increase (MiB) |')
                ->toContain('test/compiler-a')
                ->toContain('test/compiler-b');
        });

        test('formats error results correctly', function () {
            $results = [
                'test/compiler-error' => [
                    'time'   => 'Error: compilation failed',
                    'size'   => 'N/A',
                    'memory' => 'N/A',
                ],
            ];

            $table = ReportGenerator::formatTable($results);

            expect($table)->toContain('test/compiler-error')
                ->toContain('Error: compilation failed')
                ->toContain('N/A');
        });

        test('keeps a multiline scssphp diagnostic in a single result cell', function (array $statistics, string $remainingCells) {
            $diagnostic = <<<'SCSSPHP'
Error: Undefined variable.
  ,
1 | .test { color: $missing; }
  |                ^^^^^^^^
  '
  - 1:16  root stylesheet
SCSSPHP;

            $table = ReportGenerator::formatTable([
                'test\adapter|scssphp' => [
                    'time'      => $diagnostic,
                    'size'      => 'N/A',
                    'memory'    => 'N/A',
                    'sourceMap' => "No <map>|file\r\nCheck\rsettings\nagain",
                    ...$statistics,
                ],
            ]);

            $lines = preg_split('/\r\n|\r|\n/', rtrim($table, "\r\n"));

            expect($lines)->toHaveCount(3)
                ->and($lines[2])->toBe(
                    '| test\\\\adapter\\|scssphp | Error: Undefined variable.<br>  ,'
                    . '<br>1 \\| .test { color: $missing; }<br>  \\|                ^^^^^^^^'
                    . "<br>  '<br>  - 1:16  root stylesheet"
                    . $remainingCells
                    . ' | No &lt;map&gt;\\|file<br>Check<br>settings<br>again |',
                );
        })->with([
            'legacy results'   => [[], ' | N/A | N/A'],
            'detailed results' => [
                ['samplesSeconds' => [0.003], 'statistics' => null],
                ' | 1 | N/A | N/A | N/A | N/A | N/A | N/A',
            ],
        ]);

        test('formats detailed statistics in milliseconds alongside source map status', function () {
            $table = ReportGenerator::formatTable([
                'fast' => [
                    'time'           => 0.000004,
                    'size'           => 0.25,
                    'memory'         => 1.0,
                    'sourceMap'      => 'Saved after timing',
                    'samplesSeconds' => [0.000003, 0.000005],
                    'statistics'     => [
                        'count'                 => 2,
                        'meanMs'                => 0.004,
                        'medianMs'              => 0.004,
                        'p95Ms'                 => 0.005,
                        'compilationsPerSecond' => 250000.0,
                    ],
                ],
            ]);

            expect($table)
                ->toContain('| Trimmed mean (ms) | Samples | Mean (ms) | Median (ms) | p95 (ms) | Compilations/s |')
                ->toContain('| fast | 0.004 | 2 | 0.004 | 0.004 | 0.005 | 250000.000 | 0.25 | 1.00 | Saved after timing |');
        });

        test('shows the sample count and unavailable statistics for a failed series', function () {
            $table = ReportGenerator::formatTable([
                'failing' => [
                    'time'           => 'Error: compilation failed',
                    'size'           => 'N/A',
                    'memory'         => 'N/A',
                    'samplesSeconds' => [0.003],
                    'statistics'     => null,
                ],
            ]);

            expect($table)->toContain('| Trimmed mean (ms) | Samples |')
                ->toContain('| failing | Error: compilation failed | 1 | N/A | N/A | N/A | N/A | N/A | N/A |');
        });
    });

    describe('updateMarkdownFile()', function () {
        test('updates OS and PHP version in markdown', function () {
            $markdown = <<<MARKDOWN
# Benchmark

## Test Environment

- **OS**: Windows 10
- **PHP version**: 8.0.0
- **Testing method**: Test

## Results

| Compiler | Time (sec) | CSS Size (KB) | Memory (MB) |
|------------|-------------|---------------|-------------|
| old/compiler | 1.0000 | 100.00 | 10.00 |

*Note: These results are approximate.*
MARKDOWN;

            $filePath = $this->tempDir . '/benchmark.md';

            file_put_contents($filePath, $markdown);

            $results = [
                'new/compiler' => [
                    'time'   => 0.5000,
                    'size'   => 50.00,
                    'memory' => 5.00,
                ],
            ];

            ReportGenerator::updateMarkdownFile($filePath, $results);

            $content = file_get_contents($filePath);

            expect($content)->toContain('new/compiler')
                ->toContain('0.5000')
                ->toContain('- **OS**: ' . OsDetector::detect())
                ->toContain('- **PHP version**: ' . PHP_VERSION)
                ->toContain('*Note: These results are approximate.*');
        });

        test('preserves the surrounding document and the next table on each update', function (string $eol) {
            $prefix = implode($eol, [
                '# Benchmark',
                '',
                '- **PHP version**: 8.0.0',
                '',
                '~~~markdown',
                '- **OS**: example only',
                '| Compiler | Time (sec) |',
                '| --- | --- |',
                '| example/compiler | 1.0 |',
                '~~~',
                '',
                '```markdown',
                '| Compiler | Time (sec) |',
                '| --- | --- |',
                '| fenced/compiler | 2.0 |',
                '```',
                '',
                '| Compiler | Version | CSS output style |',
                '|---|---|---|',
                '| stable/compiler | 1.0 | expanded |',
                '',
                '## Results',
                '',
                '',
            ]);

            $old = implode($eol, [
                '| Compiler | Time (sec) | CSS Size (KB) | Memory (MB) |',
                '|:---|---:|---:|---:|',
                '| old/compiler | 1.0000 | 100.00 | 10.00 |',
            ]);

            $suffix = $eol . implode($eol, [
                '| Comparison | Version |',
                '| --- | --- |',
                '| another/compiler | 3.0 |',
                '',
                '## Interpretation',
                '',
                '- **PHP version**: historical value',
                'Keep the notes and trailing blank line.',
                '',
                '',
            ]);

            $file = $this->tempDir . '/benchmark.md';

            file_put_contents($file, $prefix . $old . $suffix);

            $newPrefix = str_replace('- **PHP version**: 8.0.0', '- **PHP version**: ' . PHP_VERSION, $prefix);

            foreach (['first/compiler', 'second/compiler', 'second/compiler'] as $compiler) {
                $time    = $compiler === 'first/compiler' ? "Error: Undefined variable.\n1 | .test { color: \$missing; }" : 0.5;
                $results = [$compiler => ['time' => $time, 'size' => 50, 'memory' => 5]];

                ReportGenerator::updateMarkdownFile($file, $results);

                $table = str_replace(PHP_EOL, $eol, rtrim(ReportGenerator::formatTable($results), "\r\n"));

                expect(file_get_contents($file))->toBe($newPrefix . $table . $suffix);
            }
        })->with(["\n", "\r\n"]);

        test('preserves a UTF-8 BOM and the absence of a final newline', function () {
            $file = $this->tempDir . '/benchmark.md';

            file_put_contents($file, "\xEF\xBB\xBF| Compiler | Time (sec) |\n| --- | --- |\n| old/compiler | 1.0 |");

            ReportGenerator::updateMarkdownFile($file, []);

            $table = str_replace(PHP_EOL, "\n", rtrim(ReportGenerator::formatTable([]), "\r\n"));
            expect(file_get_contents($file))->toBe("\xEF\xBB\xBF" . $table);
        });

        test('keeps the original bytes and cleans up when updating fails', function (string $failure) {
            $file     = $this->tempDir . '/benchmark.md';
            $original = "| Compiler | Time (sec) |\n| --- | --- |\n| old/compiler | 1.0 |\n\nKeep this.";

            file_put_contents($file, $original);

            MarkdownFileFailures::${$failure} = realpath($file);
            try {
                expect(fn() => ReportGenerator::updateMarkdownFile($file, []))->toThrow(RuntimeException::class);
            } finally {
                MarkdownFileFailures::${$failure} = null;
            }

            expect(file_get_contents($file))->toBe($original)
                ->and(scandir($this->tempDir))->toBe(['.', '..', 'benchmark.md']);
        })->with(['readPath', 'replacePath']);

        test('updates the results table in a detailed report without touching compiler metadata', function () {
            $report   = (new BenchmarkRunner())->runReport();
            $file     = $this->tempDir . '/benchmark.md';
            $original = ReportGenerator::formatReport($report);

            file_put_contents($file, $original);

            $results = ['new/compiler' => [
                'time'           => 0.1,
                'size'           => 3,
                'memory'         => 1,
                'samplesSeconds' => [0.1],
                'statistics'     => null,
            ]];

            ReportGenerator::updateMarkdownFile($file, $results);
            ReportGenerator::updateMarkdownFile($file, $results);

            expect(file_get_contents($file))->toBe(
                str_replace(ReportGenerator::formatTable([]), ReportGenerator::formatTable($results), $original),
            );
        });

        test('does not fail on missing file', function () {
            expect(fn() => ReportGenerator::updateMarkdownFile('/nonexistent/file.md', []))
                ->not->toThrow(Exception::class);
        });

        test('does not fail when table is missing', function () {
            $markdown = "# Benchmark\n\n- **PHP version**: old\n\n| Compiler | Time (sec) |\nNo separator here";
            $filePath = $this->tempDir . '/benchmark.md';

            file_put_contents($filePath, $markdown);

            expect(fn() => ReportGenerator::updateMarkdownFile($filePath, []))
                ->not->toThrow(Exception::class);

            expect(file_get_contents($filePath))->toBe($markdown);
        });
    });
});
