<?php

declare(strict_types=1);

use Bugo\BenchmarkUtils\TimingStatistics;

test('calculates statistics over every sample', function (int $count, float $medianMs, float $p95Ms) {
    $samples    = array_map(static fn(int $ms): float => $ms / 1000.0, range($count, 1));
    $statistics = TimingStatistics::calculate($samples);

    expect($statistics['count'])->toBe($count)
        ->and(round($statistics['medianMs'], 6))->toBe($medianMs)
        ->and(round($statistics['p95Ms'], 6))->toBe($p95Ms)
        ->and(round($statistics['meanMs'], 6))->toBe($medianMs)
        ->and(round($statistics['compilationsPerSecond'], 6))->toBe(round(1000.0 / $medianMs, 6));
})->with([
    'one'    => [1, 1.0, 1.0],
    'two'    => [2, 1.5, 2.0],
    'five'   => [5, 3.0, 5.0],
    'ten'    => [10, 5.5, 10.0],
    'twenty' => [20, 10.5, 19.0],
]);

test('distinguishes the mean from the median for skewed samples', function () {
    $statistics = TimingStatistics::calculate([0.020, 0.001, 0.002]);

    expect(round($statistics['meanMs'], 3))->toBe(7.667)
        ->and($statistics['medianMs'])->toBe(2.0)
        ->and($statistics['p95Ms'])->toBe(20.0);
});

test('has no statistics for an empty series', function () {
    expect(TimingStatistics::calculate([]))->toBeNull();
});

test('leaves throughput undefined when the mean is zero', function () {
    expect(TimingStatistics::calculate([0.0, 0.0]))->toBe([
        'count'                 => 2,
        'meanMs'                => 0.0,
        'medianMs'              => 0.0,
        'p95Ms'                 => 0.0,
        'compilationsPerSecond' => null,
    ]);
});

test('rejects invalid sample durations', function (mixed $sample) {
    expect(fn() => TimingStatistics::calculate([$sample]))->toThrow(InvalidArgumentException::class);
})->with([-0.001, INF, NAN, '0.001']);
