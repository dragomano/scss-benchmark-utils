<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

class ReportGenerator
{
    public static function formatTable(array $results): string
    {
        $withSourceMaps = array_column($results, 'sourceMap')  !== [];
        $detailed       = array_column($results, 'statistics') !== [];

        $timingHeader = $detailed
            ? 'Trimmed mean (ms) | Samples | Mean (ms) | Median (ms) | p95 (ms) | Compilations/s'
            : 'Time (sec)';

        $table = "| Compiler | $timingHeader | CSS Size (KB) | Memory (MB) |"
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
