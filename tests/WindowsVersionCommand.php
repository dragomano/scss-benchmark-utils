<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

final class WindowsVersionCommand
{
    /** @var array{string|false, list<string>, int}|null */
    public static ?array $response = null;
}

function exec(string $command, ?array &$output = null, ?int &$exitCode = null): string|false
{
    if (WindowsVersionCommand::$response === null) {
        return \exec($command, $output, $exitCode);
    }

    [$lastLine, $output, $exitCode] = WindowsVersionCommand::$response;

    return $lastLine;
}
