<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

final class FileFailures
{
    public static ?string $readPath = null;

    public static ?string $replacePath = null;

    public static ?string $movePath = null;

    public static ?string $temporaryDirectory = null;

    public static ?string $fallbackDirectory = null;

    public static bool $failWrite = false;
}

function file_get_contents(string $path, mixed ...$options): string|false
{
    return $path === FileFailures::$readPath ? false : \file_get_contents($path, ...$options);
}

function file_put_contents(string $path, mixed ...$options): int|false
{
    return FileFailures::$failWrite ? false : \file_put_contents($path, ...$options);
}

function rename(string $from, string $to, mixed ...$options): bool
{
    return $from !== FileFailures::$movePath && $to !== FileFailures::$replacePath && \rename($from, $to, ...$options);
}

function tempnam(string $directory, string $prefix): string|false
{
    if ($directory !== FileFailures::$temporaryDirectory) {
        return \tempnam($directory, $prefix);
    }

    return FileFailures::$fallbackDirectory === null ? false : \tempnam(FileFailures::$fallbackDirectory, $prefix);
}
