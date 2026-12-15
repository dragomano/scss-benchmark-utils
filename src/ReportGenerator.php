<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

class ReportGenerator
{
    /**
     * Render the complete Markdown report returned by BenchmarkRunner::runReport().
     */
    public static function formatReport(array $report): string
    {
        $conditions = $report['conditions'];
        $results    = $report['results'];
        $jit        = match ($conditions['jitActive']) {
            true    => 'On',
            false   => 'Off',
            default => 'Unknown',
        };

        $settings = [
            'OS'                     => $conditions['os'],
            'PHP version'            => $conditions['phpVersion'],
            'PHP SAPI'               => $conditions['phpSapi'],
            'JIT active'             => $jit,
            'opcache.jit setting'    => $conditions['jitSetting'],
            'Benchmark mode'         => $conditions['mode'],
            'Source maps requested'  => $conditions['sourceMaps'] ? 'Yes' : 'No',
            'Save runner artifacts'  => ($conditions['saveArtifacts'] ?? true) ? 'Yes' : 'No',
            'Verify CSS stability'   => ($conditions['verifyCssStability'] ?? false) ? 'Yes' : 'No',
            'Memory metric'          => $conditions['memoryMetric'] ?? null,
            'Series per compiler'    => $conditions['seriesPerCompiler'],
            'Warmups per series'     => $conditions['warmupsPerSeries'],
            'Samples per series'     => $conditions['samplesPerSeries'],
            'Operations per sample'  => $conditions['operationsPerSample'],
            'Requested trim per end' => $conditions['requestedTrimPerEnd'],
            'Planned trim per end'   => $conditions['plannedTrimPerEnd'],
        ];

        $lines = ['## Run conditions', '', '| Setting | Value |', '| --- | --- |'];

        foreach ($settings as $name => $value) {
            $lines[] = "| $name | " . self::reportCell($value) . ' |';
        }

        $lines[] = '';
        $lines[] = '| SCSS input | File | Bytes | SHA-256 |';
        $lines[] = '| --- | --- | ---: | --- |';

        foreach ($report['inputs'] as $kind => $input) {
            $lines[] = '| ' . implode(' | ', [
                self::reportCell($kind),
                self::reportCell($input['name'] ?? null),
                self::reportCell($input['bytes']),
                self::reportCell($input['sha256']),
            ]) . ' |';
        }

        if ($report['inputs'] === []) {
            $lines[] = '| Not provided | N/A | N/A | N/A |';
        }

        $lines[] = '';
        $lines[] = '| Compiler | Version | CSS output style |';
        $lines[] = '| --- | --- | --- |';

        foreach (array_keys($results) as $name) {
            $metadata = $report['compilers'][$name] ?? [];
            $lines[]  = '| ' . implode(' | ', [
                self::reportCell($name),
                self::reportCell($metadata['version'] ?? null),
                self::reportCell($metadata['outputStyle'] ?? null),
            ]) . ' |';
        }

        $lines[] = '';
        $lines[] = '## Results';
        $lines[] = '';

        return implode(PHP_EOL, $lines) . PHP_EOL . self::formatTable($results);
    }

    private static function reportCell(string|int|null $value): string
    {
        return strtr(htmlspecialchars((string) ($value ?? 'N/A'), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), [
            '\\'   => '\\\\',
            '|'    => '\\|',
            "\r\n" => ' ',
            "\r"   => ' ',
            "\n"   => ' ',
        ]);
    }

    public static function formatTable(array $results): string
    {
        $withSourceMaps = array_column($results, 'sourceMap')  !== [];
        $detailed       = array_column($results, 'statistics') !== [];

        $timingHeader = $detailed
            ? 'Trimmed mean (ms) | Samples | Mean (ms) | Median (ms) | p95 (ms) | Compilations/s'
            : 'Time (sec)';

        $table = "| Compiler | $timingHeader | CSS Size (KB) | PHP peak increase (MiB) |"
            . ($withSourceMaps ? ' Source map |' : '') . PHP_EOL;

        $table .= $detailed
            ? '|' . str_repeat('------------|', 9)
            : '|------------|-------------|---------------|-------------|';

        $table .= ($withSourceMaps ? '------------|' : '') . PHP_EOL;

        foreach ($results as $name => $data) {
            $timeStr = $detailed
                ? self::formatDetailedTiming($data)
                : (is_numeric($data['time']) ? number_format($data['time'], 4) : $data['time']);

            $sizeStr = is_numeric($data['size']) ? number_format($data['size'], 2) : $data['size'];
            $memStr  = is_numeric($data['memory']) ? number_format($data['memory'], 2) : $data['memory'];

            $table .= "| $name | $timeStr | $sizeStr | $memStr |"
                . ($withSourceMaps ? ' ' . ($data['sourceMap'] ?? 'N/A') . ' |' : '') . PHP_EOL;
        }

        return $table;
    }

    private static function formatDetailedTiming(array $data): string
    {
        $time       = is_numeric($data['time']) ? number_format((float) $data['time'] * 1000, 3, '.', '') : $data['time'];
        $statistics = $data['statistics'] ?? [];
        $cells      = [$time, $statistics['count'] ?? count($data['samplesSeconds'] ?? [])];

        foreach (['meanMs', 'medianMs', 'p95Ms', 'compilationsPerSecond'] as $key) {
            $value   = $statistics[$key] ?? null;
            $cells[] = $value === null ? 'N/A' : number_format($value, 3, '.', '');
        }

        return implode(' | ', $cells);
    }

    public static function updateMarkdownFile(string $filePath, array $results): void
    {
        if (! file_exists($filePath)) {
            return;
        }

        $content = file_get_contents($filePath);
        $content = preg_replace('/- \*\*OS\*\*: .+/', '- **OS**: ' . OsDetector::detect(), $content);
        $content = preg_replace('/- \*\*PHP version\*\*: .+/', '- **PHP version**: ' . PHP_VERSION, (string) $content);

        $tableStart = strpos((string) $content, '| Compiler');

        if ($tableStart === false) {
            return;
        }

        $tableOld = substr((string) $content, $tableStart);
        $newTable = self::formatTable($results);
        $content  = str_replace($tableOld, $newTable, $content);

        file_put_contents($filePath, $content);
    }
}
