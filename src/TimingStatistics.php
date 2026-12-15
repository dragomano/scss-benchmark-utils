<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

use InvalidArgumentException;

final class TimingStatistics
{
    /**
     * @param  list<int|float>  $samplesSeconds
     * @return array{count: int, meanMs: float, medianMs: float, p95Ms: float, compilationsPerSecond: ?float}|null
     */
    public static function calculate(array $samplesSeconds): ?array
    {
        $count = count($samplesSeconds);

        if ($count === 0) {
            return null;
        }

        foreach ($samplesSeconds as $sample) {
            if ((! is_float($sample) && ! is_int($sample)) || ! is_finite($sample) || $sample < 0) {
                throw new InvalidArgumentException('Timing samples must be finite, non-negative durations in seconds.');
            }
        }

        sort($samplesSeconds, SORT_NUMERIC);

        $mean   = array_sum($samplesSeconds) / $count;
        $middle = intdiv($count, 2);

        $median = $count % 2 === 0
            ? ($samplesSeconds[$middle - 1] + $samplesSeconds[$middle]) / 2
            : $samplesSeconds[$middle];

        $p95Index = (int) ceil(0.95 * $count) - 1;

        return [
            'count'                 => $count,
            'meanMs'                => $mean * 1000.0,
            'medianMs'              => $median * 1000.0,
            'p95Ms'                 => $samplesSeconds[$p95Index] * 1000.0,
            'compilationsPerSecond' => $mean > 0 ? 1.0 / $mean : null,
        ];
    }
}
