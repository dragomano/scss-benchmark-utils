<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

use InvalidArgumentException;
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

    private bool $saveArtifacts = true;

    private bool $verifyCssStability = false;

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
        if ($runs < 1) {
            throw new InvalidArgumentException("Number of measured runs must be at least 1, got $runs");
        }

        $this->runs = $runs;

        return $this;
    }

    public function setWarmupRuns(int $warmupRuns): self
    {
        if ($warmupRuns < 0) {
            throw new InvalidArgumentException("Number of warmup runs must be non-negative, got $warmupRuns");
        }

        $this->warmupRuns = $warmupRuns;

        return $this;
    }

    public function setTrimCount(int $trimCount): self
    {
        if ($trimCount < 0) {
            throw new InvalidArgumentException("Trim count must be non-negative, got $trimCount");
        }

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

    public function setSaveArtifacts(bool $enabled): self
    {
        $this->saveArtifacts = $enabled;

        return $this;
    }

    public function setVerifyCssStability(bool $enabled): self
    {
        $this->verifyCssStability = $enabled;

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
        $code       = $this->code;
        $sourceFile = $this->sourceFile;
        $status     = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $jitSetting = ini_get('opcache.jit');

        $conditions = [
            'os'                  => OsDetector::detect(),
            'phpVersion'          => PHP_VERSION,
            'phpSapi'             => PHP_SAPI,
            'jitActive'           => $status['jit']['on'] ?? null,
            'jitSetting'          => $jitSetting === false ? null : $jitSetting,
            'mode'                => $this->mode->value,
            'sourceMaps'          => $this->sourceMaps,
            'saveArtifacts'       => $this->saveArtifacts,
            'verifyCssStability'  => $this->verifyCssStability,
            'memoryMetric'        => 'Increase in PHP-managed peak memory above usage after warmup (MiB). Child-process memory is excluded.',
            'seriesPerCompiler'   => 1,
            'warmupsPerSeries'    => $this->warmupRuns,
            'samplesPerSeries'    => $this->runs,
            'operationsPerSample' => 1,
            'requestedTrimPerEnd' => $this->trimCount,
            'plannedTrimPerEnd'   => $this->trimPerEnd($this->runs),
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
        if ($this->saveArtifacts) {
            $this->validateArtifactPaths(PHP_OS_FAMILY === 'Windows');
        }

        $results = [];

        foreach ($this->compilers as $name => $entry) {
            // PHP casts names like '123' to integer array keys.
            $results[$name] = $this->benchmarkCompiler(
                (string) $name,
                $entry['factory'],
                $entry['writesSourceMap'],
                $detailed,
            );
        }

        return $results;
    }

    private function validateArtifactPaths(bool $caseInsensitive): void
    {
        $namesByPath = [];

        foreach (array_keys($this->compilers) as $name) {
            $path         = $this->getCssFile((string) $name);
            $key          = $caseInsensitive ? strtolower($path) : $path;
            $previousName = $namesByPath[$key] ?? null;

            if ($previousName === null && $caseInsensitive) {
                $pattern = '~\A' . preg_quote($key, '~') . '\z~iu';

                foreach ($namesByPath as $registeredPath => $registeredName) {
                    if (preg_match($pattern, $registeredPath) === 1) {
                        $previousName = $registeredName;

                        break;
                    }
                }
            }

            if ($previousName !== null) {
                throw new InvalidArgumentException(sprintf(
                    'Compilers "%s" and "%s" share the artifact path "%s".',
                    $previousName,
                    $name,
                    $path,
                ));
            }

            $namesByPath[$key] = $name;
        }
    }

    private function benchmarkCompiler(string $name, callable $factory, bool $writesSourceMap, bool $detailed): array
    {
        $samples = [];

        try {
            [$css, $sourceMap, $returnedMaps, $memDelta] = $this->measureCompiler($name, $factory, $samples);

            $trimmedTimes = $this->processTimes($samples);

            $data = [
                'time'   => array_sum($trimmedTimes) / count($trimmedTimes),
                'size'   => strlen($css) / 1024.0,
                'memory' => $memDelta,
            ];

            if ($this->sourceMaps) {
                if ($writesSourceMap) {
                    $data['sourceMap'] = 'Written during compilation';
                } elseif ($returnedMaps) {
                    $data['sourceMap'] = $this->saveArtifacts ? 'Saved after timing' : 'Returned without saving';
                } else {
                    $data['sourceMap'] = 'Unavailable';
                    $data['time']      = 'N/A';
                }
            }

            if ($this->saveArtifacts) {
                $mapToSave = $this->sourceMaps && ! $writesSourceMap && $returnedMaps ? $sourceMap : null;

                $this->saveResults($name, $css, $mapToSave, $writesSourceMap);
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
        $cssHash      = null;
        $returnedMaps = true;
        $compiler     = $this->mode === BenchmarkMode::Warm
            ? $this->resolveCompilerAdapter($name, $factory())
            : null;

        try {
            $this->warmup($name, $factory, $compiler);

            gc_collect_cycles();
            memory_reset_peak_usage();

            $memBaseline = memory_get_usage();

            for ($i = 0; $i < $this->runs; $i++) {
                unset($css, $sourceMap);

                $start  = hrtime(true);
                $result = $compiler?->compile($this->code, $this->sourceFile, $this->sourceMaps)
                    ?? $this->compileCold($name, $factory);

                $samples[] = (hrtime(true) - $start) / 1e9;

                if ($this->verifyCssStability) {
                    $hash = hash('sha256', $result->css, true);
                    $cssHash ??= $hash;

                    if ($hash !== $cssHash) {
                        throw new RuntimeException('CSS output changed at sample ' . ($i + 1));
                    }
                }

                $css          = $result->css;
                $sourceMap    = $result->sourceMap;
                $returnedMaps = $returnedMaps && $sourceMap !== null && $sourceMap !== '';

                unset($result);
            }

            $memDelta = (memory_get_peak_usage() - $memBaseline) / (1024.0 ** 2);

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
        return min($this->trimCount, intdiv($sampleCount - 1, 2));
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

    private function saveResults(string $name, string $css, ?string $sourceMap, bool $writesSourceMap): void
    {
        $cssFile = $this->getCssFile($name);
        $mapFile = $cssFile . '.map';

        if (
            ! $writesSourceMap
            && $sourceMap === null
            && (file_exists($mapFile) || is_link($mapFile))
        ) {
            $this->replaceCssWithoutMap($cssFile, $css, $mapFile);

            return;
        }

        $this->writeArtifact($cssFile, $css, 'CSS');

        if ($sourceMap !== null) {
            $this->writeArtifact($mapFile, $sourceMap, 'source map');
        }
    }

    private function replaceCssWithoutMap(string $cssFile, string $css, string $mapFile): void
    {
        $cssError = "Unable to write CSS: $cssFile";
        $mapError = "Unable to remove stale source map: $mapFile";
        $target   = realpath($cssFile) ?: $cssFile;

        if (file_exists($target) && (! is_file($target) || ! is_writable($target))) {
            throw new RuntimeException($cssError);
        }

        if (is_dir($mapFile) || (PHP_OS_FAMILY === 'Windows' && is_file($mapFile) && ! is_writable($mapFile))) {
            throw new RuntimeException($mapError);
        }

        $temporaryCss = $this->createArtifactTempFile($target, $cssError);

        try {
            $permissions = file_exists($target) ? @fileperms($target) : 0666 & ~umask();

            if ($permissions === false
                || @file_put_contents($temporaryCss, $css, LOCK_EX) !== strlen($css)
                || ! @chmod($temporaryCss, $permissions & 0777)) {
                throw new RuntimeException($cssError);
            }

            $mapBackup = $this->createArtifactTempFile($mapFile, $mapError);

            if (! @rename($mapFile, $mapBackup)) {
                @unlink($mapBackup);

                throw new RuntimeException($mapError);
            }

            if (! @rename($temporaryCss, $target)) {
                $recovery = @rename($mapBackup, $mapFile) ? '' : " Previous source map is at $mapBackup.";

                throw new RuntimeException($cssError . $recovery);
            }

            @unlink($mapBackup);
        } finally {
            if (is_file($temporaryCss)) {
                @unlink($temporaryCss);
            }
        }
    }

    private function createArtifactTempFile(string $path, string $error): string
    {
        $directory = realpath(dirname($path));
        $temporary = $directory === false ? false : @tempnam($directory, '.benchmark-');

        if ($temporary === false || dirname($temporary) !== $directory) {
            if ($temporary !== false) {
                @unlink($temporary);
            }

            throw new RuntimeException($error);
        }

        return $temporary;
    }

    private function writeArtifact(string $path, string $contents, string $type): void
    {
        if (@file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            throw new RuntimeException("Unable to write $type: $path");
        }
    }

    private function getCssFile(string $name): string
    {
        $outputDir = $this->outputDir ?? __DIR__;
        $package   = str_replace('/', '-', $name);

        return $outputDir . DIRECTORY_SEPARATOR . "result-$package.css";
    }
}
