<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

final class MarkdownFileFailures
{
    public static ?string $readPath = null;

    public static ?string $replacePath = null;
}

function file_get_contents(string $path, mixed ...$options): string|false
{
    return $path === MarkdownFileFailures::$readPath ? false : \file_get_contents($path, ...$options);
}

function rename(string $from, string $to, mixed ...$options): bool
{
    return $to !== MarkdownFileFailures::$replacePath && \rename($from, $to, ...$options);
}
