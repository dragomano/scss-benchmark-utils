<?php

declare(strict_types=1);

use Bugo\BenchmarkUtils\OsDetector;
use Bugo\BenchmarkUtils\WindowsVersionCommand;

require_once __DIR__ . '/../WindowsVersionCommand.php';

describe('detect()', function () {
    beforeEach(function () {
        $this->result = OsDetector::detect();
    });

    test('detect returns non-empty string', function () {
        expect($this->result)->toBeString()
            ->and($this->result)->not->toBeEmpty();
    });

    test('detect returns valid os information', function () {
        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            expect($this->result)->toContain('Windows');
        } else {
            expect($this->result)->toContain(' ');
        }
    });

    test('detect returns windows version on windows', function () {
        expect($this->result)->toContain('Windows')
            ->and($this->result)->toContain('Build');
    })->onlyOnWindows();

    test('detect returns unix information on non-windows', function () {
        expect($this->result)->toBe(php_uname('s') . ' ' . php_uname('r'));
    })->skipOnWindows();

    test('detect returns unix information when os family is not windows', function () {
        expect(OsDetector::detect('Linux'))->toBe(php_uname('s') . ' ' . php_uname('r'));
    })->onlyOnWindows();
});

test('detects the Windows version from a successful command', function () {
    $version = 'Microsoft Windows [Version 10.0.22621.1]';

    WindowsVersionCommand::$response = [$version, ['', $version], 0];

    try {
        expect(OsDetector::detect('Windows'))->toBe('Windows 11 22H2 (Build 10.0.22621.1)');
    } finally {
        WindowsVersionCommand::$response = null;
    }
});

test('falls back when the Windows version command fails', function (string|false $lastLine, int $exitCode) {
    WindowsVersionCommand::$response = [$lastLine, ['Microsoft Windows [Version 10.0.22621.1]'], $exitCode];

    try {
        expect(OsDetector::detect('Windows'))->toBe(php_uname('s') . ' ' . php_uname('r'));
    } finally {
        WindowsVersionCommand::$response = null;
    }
})->with([
    'nonzero exit code'     => ['Microsoft Windows [Version 10.0.22621.1]', 1],
    'could not run command' => [false, 0],
]);

test('generates and updates reports with exec disabled', function () {
    $report = tempnam(sys_get_temp_dir(), 'benchmark-');

    try {
        file_put_contents($report, "- **OS**: Previous OS\n\n| Compiler | Time (sec) |\n| --- | --- |\n| old | 1.0 |\n");

        $script = <<<'PHP'
require 'vendor/autoload.php';

if (function_exists('exec')) {
    throw new RuntimeException('Expected exec to be disabled.');
}

echo Bugo\BenchmarkUtils\OsDetector::detect('Windows'), PHP_EOL;
echo (new Bugo\BenchmarkUtils\BenchmarkRunner())->runReport()['conditions']['os'];

Bugo\BenchmarkUtils\ReportGenerator::updateMarkdownFile($argv[1], ['new' => ['time' => 0.5, 'size' => 1, 'memory' => 0]]);
PHP;

        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=exec', '-r', $script, $report],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            dirname(__DIR__, 2),
        );

        expect(is_resource($process))->toBeTrue();

        $output = stream_get_contents($pipes[1]);

        fclose($pipes[1]);

        $exitCode = proc_close($process);
        $fallback = php_uname('s') . ' ' . php_uname('r');

        expect($exitCode)->toBe(0, $output)
            ->and($output)->toBe($fallback . PHP_EOL . $fallback)
            ->and(file_get_contents($report))->toContain("- **OS**: $fallback\n", '| new | 0.5000 |');
    } finally {
        unlink($report);
    }
});

describe('parseWindowsVersion()', function () {
    beforeEach(function () {
        $this->method = new ReflectionMethod(OsDetector::class, 'parseWindowsVersion');
    });

    test('returns default version on invalid input', function (string $output) {
        expect($this->method->invoke(null, $output))
            ->toBe(php_uname('s') . ' ' . php_uname('r'));
    })->with(['invalid output', '', 'Microsoft Windows [Version 10.0]', 'Microsoft Windows [Version 10..22621]']);

    test('returns formatted windows version on valid input', function (string $output, string $version) {
        expect($this->method->invoke(null, $output))->toBe($version);
    })->with([
        ['Microsoft Windows [Version 10.0.22621.1]', 'Windows 11 22H2 (Build 10.0.22621.1)'],
        ['Microsoft Windows [Version 10.0.19045]', 'Windows 10 Unknown (Build 10.0.19045)'],
    ]);
});

describe('getWindowsRelease()', function () {
    beforeEach(function () {
        $this->method = new ReflectionMethod(OsDetector::class, 'getWindowsRelease');
    });

    test('returns 26H1 for build 28000 and above', function () {
        expect($this->method->invoke(null, 28000))->toBe('26H1')
            ->and($this->method->invoke(null, 29000))->toBe('26H1');
    });

    test('returns 25H2 for build 26200-27999', function () {
        expect($this->method->invoke(null, 26200))->toBe('25H2')
            ->and($this->method->invoke(null, 27000))->toBe('25H2');
    });

    test('returns 24H2 for build 26100-26199', function () {
        expect($this->method->invoke(null, 26100))->toBe('24H2')
            ->and($this->method->invoke(null, 26150))->toBe('24H2');
    });

    test('returns 23H2 for build 22631-22620', function () {
        expect($this->method->invoke(null, 22631))->toBe('23H2')
            ->and($this->method->invoke(null, 23000))->toBe('23H2');
    });

    test('returns 22H2 for build 22621-22630', function () {
        expect($this->method->invoke(null, 22621))->toBe('22H2')
            ->and($this->method->invoke(null, 22625))->toBe('22H2');
    });

    test('returns 21H2 for build 22000-22620', function () {
        expect($this->method->invoke(null, 22000))->toBe('21H2')
            ->and($this->method->invoke(null, 22500))->toBe('21H2');
    });

    test('returns Unknown for build below 22000', function () {
        expect($this->method->invoke(null, 19041))->toBe('Unknown')
            ->and($this->method->invoke(null, 0))->toBe('Unknown');
    });
});
