<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

use RuntimeException;
use Throwable;

class BenchmarkRunner
{
    private array $compilers = [];

    private int $runs = 10;

    private int $warmupRuns = 2;

    private int $trimCount = 2;

    private BenchmarkMode $mode = BenchmarkMode::Warm;

    private bool $sourceMaps = false;

    private ?string $outputDir = null;

    private ?string $code = null;

    private ?string $sourceFile = null;

    public function addCompiler(string $name, callable $factory, bool $writesSourceMap = false): self
    {
        $this->compilers[$name] = ['factory' => $factory, 'writesSourceMap' => $writesSourceMap];

        return $this;
    }

    public function setRuns(int $runs): self
    {
        $this->runs = $runs;

        return $this;
    }

    public function setWarmupRuns(int $warmupRuns): self
    {
        $this->warmupRuns = $warmupRuns;

        return $this;
    }

    public function setTrimCount(int $trimCount): self
    {
        $this->trimCount = $trimCount;

        return $this;
    }

    public function setMode(BenchmarkMode $mode): self
    {
        $this->mode = $mode;

        return $this;
    }

    public function setSourceMaps(bool $enabled): self
    {
        $this->sourceMaps = $enabled;

        return $this;
    }

    public function setOutputDir(?string $dir): self
    {
        $this->outputDir = $dir;

        return $this;
    }

    public function setCode(string $code): self
    {
        $this->code = $code;

        return $this;
    }

    public function setSourceFile(?string $file): self
    {
        $this->sourceFile = $file;

        return $this;
    }

    public function run(): array
    {
        return $this->runBenchmarks(false);
    }

    /**
     * Include raw samples in seconds and statistics for each successful series.
     */
    public function runDetailed(): array
    {
        return $this->runBenchmarks(true);
    }

    /**
     * Run one detailed series per compiler and capture its benchmark conditions.
     *
     * @param  array<string, array{version?: ?string, outputStyle?: ?string}>  $compilerMetadata
     */
    public function runReport(array $compilerMetadata = []): array
    {
        $code             = $this->code;
        $sourceFile       = $this->sourceFile;
        $samplesPerSeries = max(0, $this->runs);
        $status           = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $jitSetting       = ini_get('opcache.jit');

        $conditions = [
            'os'                  => OsDetector::detect(function_exists('exec') ? PHP_OS_FAMILY : ''),
            'phpVersion'          => PHP_VERSION,
            'phpSapi'             => PHP_SAPI,
            'jitActive'           => $status['jit']['on'] ?? null,
            'jitSetting'          => $jitSetting === false ? null : $jitSetting,
            'mode'                => $this->mode->value,
            'sourceMaps'          => $this->sourceMaps,
            'seriesPerCompiler'   => 1,
            'warmupsPerSeries'    => max(0, $this->warmupRuns),
            'samplesPerSeries'    => $samplesPerSeries,
            'operationsPerSample' => 1,
            'requestedTrimPerEnd' => max(0, $this->trimCount),
            'plannedTrimPerEnd'   => $this->trimPerEnd($samplesPerSeries),
        ];

        $results = $this->runDetailed();

        return [
            'conditions' => $conditions,
            'inputs'     => $this->describeInputs($code, $sourceFile),
            'compilers'  => array_intersect_key($compilerMetadata, $results),
            'results'    => $results,
        ];
    }

    /** @deprecated Use ReportGenerator::formatTable() instead. */
    public static function formatTable(array $results): string
    {
        return ReportGenerator::formatTable($results);
    }

    /** @deprecated Use ReportGenerator::updateMarkdownFile() instead. */
    public static function updateMarkdownFile(string $filePath, array $results): void
    {
        ReportGenerator::updateMarkdownFile($filePath, $results);
    }

    private function runBenchmarks(bool $detailed): array
    {
        $results = [];

        foreach ($this->compilers as $name => $entry) {
            $results[$name] = $this->benchmarkCompiler($name, $entry['factory'], $entry['writesSourceMap'], $detailed);
        }

        return $results;
    }

    private function benchmarkCompiler(string $name, callable $factory, bool $writesSourceMap, bool $detailed): array
    {
        $samples = [];

        try {
            [$css, $sourceMap, $returnedMaps, $memDelta] = $this->measureCompiler($name, $factory, $samples);

            $this->saveResults($name, $css, $this->sourceMaps && ! $writesSourceMap && $returnedMaps ? $sourceMap : null);

            $trimmedTimes = $this->processTimes($samples);
            $cssSize      = $this->getCssSize($name);

            $data = [
                'time'   => $cssSize !== null ? array_sum($trimmedTimes) / count($trimmedTimes) : 'Error',
                'size'   => $cssSize,
                'memory' => $memDelta,
            ];

            if ($this->sourceMaps) {
                if ($writesSourceMap) {
                    $data['sourceMap'] = 'Written during compilation';
                } elseif ($returnedMaps) {
                    $data['sourceMap'] = 'Saved after timing';
                } else {
                    $data['sourceMap'] = 'Unavailable';
                    $data['time']      = 'N/A';
                }
            }
        } catch (Throwable $e) {
            $data = [
                'time'   => 'Error: ' . $e->getMessage(),
                'size'   => 'N/A',
                'memory' => 'N/A',
            ];

            if ($this->sourceMaps) {
                $data['sourceMap'] = 'N/A';
            }
        }

        if ($detailed) {
            $data['samplesSeconds'] = $samples;
            $data['statistics']     = is_float($data['time']) ? TimingStatistics::calculate($samples) : null;
        }

        return $data;
    }

    /**
     * @param  list<float>  $samples
     * @return array{string, ?string, bool, float}
     */
    private function measureCompiler(string $name, callable $factory, array &$samples): array
    {
        $css          = '';
        $sourceMap    = null;
        $returnedMaps = true;
        $compiler     = $this->mode === BenchmarkMode::Warm
            ? $this->resolveCompilerAdapter($name, $factory())
            : null;

        try {
            gc_collect_cycles();
            memory_reset_peak_usage();

            $memBaseline = memory_get_usage();

            $this->warmup($name, $factory, $compiler);

            for ($i = 0; $i < $this->runs; $i++) {
                $start  = hrtime(true);
                $result = $compiler?->compile($this->code, $this->sourceFile, $this->sourceMaps)
                    ?? $this->compileCold($name, $factory);

                $samples[] = (hrtime(true) - $start) / 1e9;

                $css          = $result->css;
                $sourceMap    = $result->sourceMap;
                $returnedMaps = $returnedMaps && $sourceMap !== null && $sourceMap !== '';

                unset($result);
            }

            $memDelta = (memory_get_peak_usage() - $memBaseline) / 1024 / 1024;

            return [$css, $sourceMap, $returnedMaps, $memDelta];
        } finally {
            $this->closeCompiler($compiler);
        }
    }

    private function warmup(string $name, callable $factory, ?CompilerAdapterInterface $compiler): void
    {
        for ($i = 0; $i < $this->warmupRuns; $i++) {
            $current = $compiler ?? $this->resolveCompilerAdapter($name, $factory());

            try {
                $current->warmup($this->code, $this->sourceFile);
            } finally {
                if ($compiler === null) {
                    $this->closeCompiler($current);

                    unset($current);
                }
            }
        }
    }

    private function compileCold(string $name, callable $factory): CompilationResult
    {
        $compiler = $this->resolveCompilerAdapter($name, $factory());

        try {
            return $compiler->compile($this->code, $this->sourceFile, $this->sourceMaps);
        } finally {
            $this->closeCompiler($compiler);
        }
    }

    private function closeCompiler(?CompilerAdapterInterface $compiler): void
    {
        if ($compiler instanceof CloseableCompilerAdapterInterface) {
            $compiler->close();
        }
    }

    private function resolveCompilerAdapter(string $name, mixed $compiler): CompilerAdapterInterface
    {
        if ($compiler instanceof CompilerAdapterInterface) {
            return $compiler;
        }

        if (is_object($compiler)) {
            return new LegacyCompilerAdapter($compiler, $name);
        }

        throw new UnsupportedCompilerException($name);
    }

    private function processTimes(array $times): array
    {
        if (count($times) === 0) {
            return $times;
        }

        sort($times);

        $trim = $this->trimPerEnd(count($times));

        for ($i = 0; $i < $trim; $i++) {
            array_shift($times);
            array_pop($times);
        }

        return $times;
    }

    private function trimPerEnd(int $sampleCount): int
    {
        return max(0, min($this->trimCount, intdiv($sampleCount - 1, 2)));
    }

    private function describeInputs(?string $code, ?string $sourceFile): array
    {
        $inputs = [];

        if ($sourceFile !== null && $sourceFile !== '') {
            $contents       = is_file($sourceFile) ? @file_get_contents($sourceFile) : false;
            $inputs['file'] = [
                'name'   => basename($sourceFile),
                'bytes'  => $contents === false ? null : strlen($contents),
                'sha256' => $contents === false ? null : hash('sha256', $contents),
            ];
        }

        if ($code !== null) {
            $inputs['string'] = [
                'bytes'  => strlen($code),
                'sha256' => hash('sha256', $code),
            ];
        }

        return $inputs;
    }

    private function saveResults(string $name, string $css, ?string $sourceMap): void
    {
        $cssFile = $this->getCssFile($name);

        file_put_contents($cssFile, $css, LOCK_EX);

        if ($sourceMap !== null) {
            $mapFile = $this->getMapFile($name);

            if (file_put_contents($mapFile, $sourceMap, LOCK_EX) !== strlen($sourceMap)) {
                throw new RuntimeException("Unable to write source map: $mapFile");
            }
        }
    }

    private function getCssSize(string $name): ?float
    {
        $cssFile = $this->getCssFile($name);

        if (file_exists($cssFile)) {
            return filesize($cssFile) / 1024;
        }

        return null;
    }

    private function getCssFile(string $name): string
    {
        $outputDir = $this->outputDir ?? __DIR__;
        $package   = str_replace('/', '-', $name);

        return $outputDir . DIRECTORY_SEPARATOR . "result-$package.css";
    }

    private function getMapFile(string $name): string
    {
        return $this->getCssFile($name) . '.map';
    }
}
