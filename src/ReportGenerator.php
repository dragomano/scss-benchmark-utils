<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

use RuntimeException;

class ReportGenerator
{
    private const string TABLE_SEPARATOR = '/^ {0,3}\|[ \t]*:?-+:?[ \t]*(?:\|[ \t]*:?-+:?[ \t]*)+\|?[ \t]*$/D';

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

    private static function reportCell(string|int|null $value, string $lineBreak = ' '): string
    {
        return strtr(htmlspecialchars((string) ($value ?? 'N/A'), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), [
            '\\'   => '\\\\',
            '|'    => '\\|',
            "\r\n" => $lineBreak,
            "\r"   => $lineBreak,
            "\n"   => $lineBreak,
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
            $timing = $detailed
                ? self::detailedTimingCells($data)
                : [is_numeric($data['time']) ? number_format($data['time'], 4) : $data['time']];

            $sizeStr = is_numeric($data['size']) ? number_format($data['size'], 2) : $data['size'];
            $memStr  = is_numeric($data['memory']) ? number_format($data['memory'], 2) : $data['memory'];
            $cells   = [$name, ...$timing, $sizeStr, $memStr];

            if ($withSourceMaps) {
                $cells[] = $data['sourceMap'] ?? null;
            }

            $escaped = array_map(static fn(string|int|null $cell): string => self::reportCell($cell, '<br>'), $cells);
            $table  .= '| ' . implode(' | ', $escaped) . ' |' . PHP_EOL;
        }

        return $table;
    }

    private static function detailedTimingCells(array $data): array
    {
        $time       = is_numeric($data['time']) ? number_format((float) $data['time'] * 1000, 3, '.', '') : $data['time'];
        $statistics = $data['statistics'] ?? [];
        $cells      = [$time, $statistics['count'] ?? count($data['samplesSeconds'] ?? [])];

        foreach (['meanMs', 'medianMs', 'p95Ms', 'compilationsPerSecond'] as $key) {
            $value   = $statistics[$key] ?? null;
            $cells[] = $value === null ? 'N/A' : number_format($value, 3, '.', '');
        }

        return $cells;
    }

    public static function updateMarkdownFile(string $filePath, array $results): void
    {
        $path = realpath($filePath);

        if ($path === false || ! is_file($path)) {
            return;
        }

        $original = @file_get_contents($path);

        if ($original === false) {
            throw new RuntimeException("Unable to read Markdown report: $filePath");
        }

        // Keep each original line ending so content outside the table stays intact.
        $bom               = str_starts_with($original, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $lines             = preg_split('/(\r\n|\n|\r)/', substr($original, strlen($bom)), -1, PREG_SPLIT_DELIM_CAPTURE);
        $fence             = null;
        $environmentFields = [];

        for ($i = 0, $count = count($lines); $i < $count; $i += 2) {
            $line = $lines[$i];

            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/D', $line, $matches)) {
                if ($fence === null) {
                    $fence = $matches[1];
                } elseif (str_starts_with($matches[1], $fence) && trim($matches[2]) === '') {
                    $fence = null;
                }

                continue;
            }

            if ($fence !== null) {
                continue;
            }

            if (preg_match('/^( {0,3}-[ \t]+\*\*(OS|PHP version)\*\*:)/', $line, $matches)) {
                $environmentFields[$matches[2]] ??= [$i, $matches[1]];
            }

            if (! preg_match('/^ {0,3}\|[ \t]*Compiler[ \t]*\|[ \t]*(?:Time(?: \((?:sec|s|ms)\))?|Trimmed mean \(ms\))[ \t]*\|/', $line)
                || ! preg_match(self::TABLE_SEPARATOR, $lines[$i + 2] ?? '')) {
                continue;
            }

            $end = $i + 4;

            while (preg_match('/^ {0,3}\|.*\|/', $lines[$end] ?? '')
                && ! preg_match(self::TABLE_SEPARATOR, $lines[$end + 2] ?? '')) {
                $end += 2;
            }

            foreach ($environmentFields as $field => [$index, $prefix]) {
                $lines[$index] = $prefix . ' ' . ($field === 'OS' ? OsDetector::detect() : PHP_VERSION);
            }

            $table = str_replace(PHP_EOL, $lines[$i + 1], rtrim(self::formatTable($results), "\r\n"));

            array_splice($lines, $i, $end - $i - 1, [$table]);

            $updated = $bom . implode('', $lines);
            if ($updated !== $original) {
                self::replaceMarkdownFile($path, $updated);
            }

            return;
        }
    }

    private static function replaceMarkdownFile(string $path, string $content): void
    {
        $directory   = dirname($path);
        $permissions = fileperms($path);
        $temporary   = @tempnam($directory, '.benchmark-');

        try {
            if ($temporary === false || dirname($temporary) !== $directory
                || $permissions === false || ! is_writable($path)
                || @file_put_contents($temporary, $content) !== strlen($content)
                || ! @chmod($temporary, $permissions & 0777)
                || ! @rename($temporary, $path)) {
                throw new RuntimeException("Unable to replace Markdown report: $path");
            }
        } finally {
            if ($temporary !== false && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
