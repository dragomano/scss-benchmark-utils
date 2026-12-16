<?php

declare(strict_types=1);

use Bugo\BenchmarkUtils\BenchmarkRunner;
use Bugo\BenchmarkUtils\BenchmarkMode;
use Bugo\BenchmarkUtils\CloseableCompilerAdapterInterface;
use Bugo\BenchmarkUtils\CompilationResult;
use Bugo\BenchmarkUtils\CompilerAdapterInterface;
use Bugo\BenchmarkUtils\FileFailures;
use Bugo\BenchmarkUtils\ReportGenerator;

require_once __DIR__ . '/../FileFailures.php';

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/benchmark_test_' . uniqid();

    mkdir($this->tempDir, 0755, true);

    $this->mockAdapter = new class ('.test { color: blue; }') implements CompilerAdapterInterface {
        public int $warmupCount = 0;

        public function __construct(private readonly string $css) {}

        public function warmup(?string $code, ?string $sourceFile): void
        {
            $this->warmupCount++;
        }

        public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
        {
            return new CompilationResult($this->css);
        }
    };

    $this->mockAdapterWithSourceMap = new class ('.test { color: orange; }', '{"sources": ["test.scss"]}') implements CompilerAdapterInterface {
        public int $warmupCount = 0;

        public array $sourceMapRequests = [];

        public function __construct(private readonly string $css, private readonly string $sourceMap) {}

        public function warmup(?string $code, ?string $sourceFile): void
        {
            $this->warmupCount++;
        }

        public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
        {
            $this->sourceMapRequests[] = $includeSourceMap;

            return new CompilationResult($this->css, $includeSourceMap ? $this->sourceMap : null);
        }
    };

    $this->mockLegacyCompilerWithResultObject = new readonly class ('.test { color: orange; }') {
        public function __construct(private string $css) {}

        public function compileString(string $scss): object
        {
            return new readonly class ($this->css) {
                public function __construct(private string $css) {}

                public function getCss(): string
                {
                    return $this->css;
                }

                public function getSourceMap(): string
                {
                    return '{"sources": ["test.scss"]}';
                }
            };
        }
    };

    $this->mockFailingAdapter = new class implements CompilerAdapterInterface {
        public function warmup(?string $code, ?string $sourceFile): void {}

        public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
        {
            throw new Exception('Compilation failed');
        }
    };
});

afterEach(function () {
    recursiveDelete($this->tempDir);
});

describe('BenchmarkRunner', function () {
    test('addCompiler returns self for fluent interface', function () {
        $runner = new BenchmarkRunner();
        $result = $runner->addCompiler('test-compiler', fn() => new stdClass());

        expect($result)->toBe($runner);
    });

    test('setRuns returns self for fluent interface', function () {
        $runner = new BenchmarkRunner();
        $result = $runner->setRuns(50);

        expect($result)->toBe($runner);
    });

    test('setWarmupRuns returns self for fluent interface', function () {
        $runner = new BenchmarkRunner();
        $result = $runner->setWarmupRuns(5);

        expect($result)->toBe($runner);
    });

    test('setTrimCount returns self for fluent interface', function () {
        $runner = new BenchmarkRunner();
        $result = $runner->setTrimCount(3);

        expect($result)->toBe($runner);
    });

    test('rejects invalid counts without starting the compiler or touching artifacts', function (string $setter, int $count, string $message) {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-configured.css';
        $mapFile = $cssFile . '.map';

        file_put_contents($cssFile, 'previous CSS');
        file_put_contents($mapFile, 'previous map');

        $factoryCalls = 0;
        $adapter      = $this->mockAdapterWithSourceMap;

        $runner = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(2)
            ->setWarmupRuns(1)
            ->setTrimCount(1)
            ->setSourceMaps(true)
            ->setOutputDir($this->tempDir)
            ->addCompiler('configured', static function () use (&$factoryCalls, $adapter): CompilerAdapterInterface {
                $factoryCalls++;

                return $adapter;
            });

        expect(fn() => $runner->{$setter}($count)->runReport())
            ->toThrow(InvalidArgumentException::class, "$message, got $count");

        expect($factoryCalls)->toBe(0)
            ->and($adapter->warmupCount)->toBe(0)
            ->and($adapter->sourceMapRequests)->toBe([])
            ->and(file_get_contents($cssFile))->toBe('previous CSS')
            ->and(file_get_contents($mapFile))->toBe('previous map');

        $report = $runner->runReport();

        expect($report['conditions'])->toMatchArray([
            'samplesPerSeries'    => 2,
            'warmupsPerSeries'    => 1,
            'requestedTrimPerEnd' => 1,
            'plannedTrimPerEnd'   => 0,
        ])->and($report['results']['configured']['time'])->toBeFloat();
    })->with([
        'zero measured runs'     => ['setRuns', 0, 'Number of measured runs must be at least 1'],
        'negative measured runs' => ['setRuns', -1, 'Number of measured runs must be at least 1'],
        'negative warmup runs'   => ['setWarmupRuns', -1, 'Number of warmup runs must be non-negative'],
        'negative trim count'    => ['setTrimCount', -1, 'Trim count must be non-negative'],
    ]);

    test('accepts one measured run with zero warmups and trim', function () {
        $result = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setTrimCount(0)
            ->setSaveArtifacts(false)
            ->addCompiler('minimum', fn() => $this->mockAdapter)
            ->runDetailed()['minimum'];

        expect($result['samplesSeconds'])->toHaveCount(1)
            ->and($result['time'])->toBe($result['samplesSeconds'][0])
            ->and($this->mockAdapter->warmupCount)->toBe(0);
    });

    test('setOutputDir returns self for fluent interface', function () {
        $runner = new BenchmarkRunner();
        $result = $runner->setOutputDir($this->tempDir);

        expect($result)->toBe($runner);
    });

    test('setCode returns self for fluent interface', function () {
        $runner = new BenchmarkRunner();
        $result = $runner->setCode('$primary: #fff; .test { color: $primary; }');

        expect($result)->toBe($runner);
    });

    test('setSourceFile returns self for fluent interface', function () {
        $runner = new BenchmarkRunner();
        $result = $runner->setSourceFile($this->tempDir . '/input.scss');

        expect($result)->toBe($runner);
    });
});

describe('formatTable()', function () {
    test('delegates to ReportGenerator', function () {
        $results = [
            'test/compiler-a' => [
                'time'   => 0.1234,
                'size'   => 45.67,
                'memory' => 1.23,
            ],
            'test/compiler-b' => [
                'time'   => 0.5678,
                'size'   => 89.01,
                'memory' => 2.34,
            ],
        ];

        $table = BenchmarkRunner::formatTable($results);

        expect($table)->toBe(ReportGenerator::formatTable($results));
    });
});

describe('updateMarkdownFile()', function () {
    test('remains compatible through BenchmarkRunner', function () {
        $markdown = <<<MARKDOWN
# Benchmark

## Test Environment

- **OS**: Windows 10
- **PHP version**: 8.0.0
- **Testing method**: Test

## Results

| Compiler | Time (sec) | CSS Size (KB) | Memory (MB) |
|------------|-------------|---------------|-------------|
| old/compiler | 1.0000 | 100.00 | 10.00 |

*Note: These results are approximate.*
MARKDOWN;

        $filePath = $this->tempDir . '/benchmark.md';

        file_put_contents($filePath, $markdown);

        $results = [
            'new/compiler' => [
                'time'   => 0.5000,
                'size'   => 50.00,
                'memory' => 5.00,
            ],
        ];

        BenchmarkRunner::updateMarkdownFile($filePath, $results);

        $content = file_get_contents($filePath);

        expect($content)->toContain('new/compiler')
            ->toContain('0.5000')
            ->and(str_replace("\r\n", "\n", $content))->toContain(str_replace(PHP_EOL, "\n", ReportGenerator::formatTable($results)))
            ->and($content)->toContain('*Note: These results are approximate.*');
    });
});

describe('run()', function () {
    test('executes all added compilers', function () {
        $runner = new BenchmarkRunner();
        $runner->setCode('.test { color: red; }');
        $runner->setRuns(1);
        $runner->setWarmupRuns(0);
        $runner->setOutputDir($this->tempDir);

        $compilerACalled = false;
        $compilerBCalled = false;
        $mockAdapter     = $this->mockAdapter;

        $runner
            ->addCompiler('compiler-a', function () use (&$compilerACalled, $mockAdapter) {
                $compilerACalled = true;

                return $mockAdapter;
            })
            ->addCompiler('compiler-b', function () use (&$compilerBCalled, $mockAdapter) {
                $compilerBCalled = true;

                return $mockAdapter;
            });

        $results = $runner->run();

        expect($compilerACalled)->toBeTrue()
            ->and($compilerBCalled)->toBeTrue()
            ->and($results)->toHaveKey('compiler-a')
            ->and($results)->toHaveKey('compiler-b');
    });

    test('runs compilers with numeric names alongside other compilers', function () {
        $report = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('123', fn() => $this->mockAdapter)
            ->addCompiler('0123', fn() => $this->mockAdapterWithSourceMap)
            ->addCompiler('other-compiler', fn() => $this->mockAdapter)
            ->runReport(['123' => ['version' => '1.2.3']]);

        $results = $report['results'];

        expect(array_keys($results))->toBe([123, '0123', 'other-compiler'])
            ->and($results[123]['time'])->toBeFloat()
            ->and($results['0123']['time'])->toBeFloat()
            ->and($results['other-compiler']['time'])->toBeFloat()
            ->and(file_get_contents($this->tempDir . '/result-123.css'))->toContain('color: blue')
            ->and(file_get_contents($this->tempDir . '/result-0123.css'))->toContain('color: orange')
            ->and(ReportGenerator::formatReport($report))->toContain('| 123 | 1.2.3 |', '| 0123 |');
    });

    test('creates result files', function () {
        $runner = new BenchmarkRunner();
        $runner->setCode('.test { color: red; }');
        $runner->setRuns(1);
        $runner->setWarmupRuns(0);
        $runner->setOutputDir($this->tempDir);
        $runner->addCompiler('test-compiler', fn() => $this->mockAdapter);
        $runner->run();

        expect($this->tempDir . DIRECTORY_SEPARATOR . 'result-test-compiler.css')->toBeFile()
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-test-compiler.css'))
            ->toContain('color: blue');
    });

    test('handles compiler name with slash correctly', function () {
        $runner = new BenchmarkRunner();
        $runner->setCode('.test { color: red; }');
        $runner->setRuns(1);
        $runner->setWarmupRuns(0);
        $runner->setOutputDir($this->tempDir);
        $runner->addCompiler('vendor/package-name', fn() => $this->mockAdapter);
        $runner->run();

        expect($this->tempDir . DIRECTORY_SEPARATOR . 'result-vendor-package-name.css')->toBeFile();
    });

    test('rejects conflicting artifact paths before creating compilers', function (string $method) {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-acme-tool.css';
        $mapFile = $cssFile . '.map';

        file_put_contents($cssFile, 'previous CSS');
        file_put_contents($mapFile, 'previous map');

        $calls   = [];
        $adapter = $this->mockAdapterWithSourceMap;
        $runner  = (new BenchmarkRunner())
            ->setRuns(1)
            ->setWarmupRuns(1)
            ->setSourceMaps(true)
            ->setOutputDir($this->tempDir);

        foreach (['acme/tool', 'acme-tool'] as $name) {
            $runner->addCompiler($name, static function () use (&$calls, $name, $adapter): CompilerAdapterInterface {
                $calls[] = $name;

                return $adapter;
            });
        }

        expect(fn() => $runner->$method())->toThrow(
            InvalidArgumentException::class,
            "Compilers \"acme/tool\" and \"acme-tool\" share the artifact path \"$cssFile\".",
        );

        expect($calls)->toBe([])
            ->and($adapter->warmupCount)->toBe(0)
            ->and(file_get_contents($cssFile))->toBe('previous CSS')
            ->and(file_get_contents($mapFile))->toBe('previous map');

        $results = $runner->setSaveArtifacts(false)->run();

        expect($calls)->toBe(['acme/tool', 'acme-tool'])
            ->and($results['acme/tool']['time'])->toBeFloat()
            ->and($results['acme-tool']['time'])->toBeFloat()
            ->and(file_get_contents($cssFile))->toBe('previous CSS')
            ->and(file_get_contents($mapFile))->toBe('previous map');
    })->with(['run', 'runDetailed', 'runReport']);

    test('rejects artifact paths differing only in case on Windows', function (string $first, string $second) {
        $runner = (new BenchmarkRunner())
            ->setOutputDir($this->tempDir)
            ->addCompiler($first, fn() => $this->mockAdapter)
            ->addCompiler($second, fn() => $this->mockAdapter);

        expect(fn() => $runner->run())->toThrow(InvalidArgumentException::class, "Compilers \"$first\" and \"$second\"");
    })->with([
        'ASCII'   => ['acme-tool', 'Acme-Tool'],
        'Unicode' => ['acme-Ä', 'acme-ä'],
    ])->onlyOnWindows();

    test('applies the selected case sensitivity to Unicode artifact paths', function () {
        $runner = (new BenchmarkRunner())
            ->setOutputDir($this->tempDir)
            ->addCompiler('acme-tool', fn() => $this->mockAdapter)
            ->addCompiler('acme-Ä', fn() => $this->mockAdapter)
            ->addCompiler('acme-ä', fn() => $this->mockAdapter);

        $validate = new ReflectionMethod(BenchmarkRunner::class, 'validateArtifactPaths');

        expect(fn() => $validate->invoke($runner, false))->not->toThrow(InvalidArgumentException::class)
            ->and(fn() => $validate->invoke($runner, true))->toThrow(
                InvalidArgumentException::class,
                'Compilers "acme-Ä" and "acme-ä"',
            );
    });

    test('handles compiler exception gracefully', function () {
        $runner = new BenchmarkRunner();
        $runner->setCode('.test { color: red; }');
        $runner->setRuns(1);
        $runner->setWarmupRuns(0);
        $runner->setOutputDir($this->tempDir);
        $runner->addCompiler('failing-compiler', fn() => $this->mockFailingAdapter);

        $results = $runner->run();

        expect($results)->toHaveKey('failing-compiler')
            ->and($results['failing-compiler']['time'])->toContain('Error');
    });

    test('returns error when factory returns unsupported compiler', function () {
        $runner = new BenchmarkRunner();
        $runner->setCode('.test { color: red; }');
        $runner->setRuns(1);
        $runner->setWarmupRuns(0);
        $runner->setOutputDir($this->tempDir);
        $runner->addCompiler('unsupported-compiler', fn() => 'invalid');

        $results = $runner->run();

        expect($results)->toHaveKey('unsupported-compiler')
            ->and($results['unsupported-compiler']['time'])->toContain('Error');
    });

    test('reports invalid legacy results and accepts an empty CSS string', function () {
        $factory = static fn(mixed $value) => new readonly class ($value) {
            public function __construct(private mixed $value) {}

            public function compileString(string $scss): mixed
            {
                return $this->value;
            }
        };

        $falseCss = $this->tempDir . '/result-legacy-false.css';
        $nullCss  = $this->tempDir . '/result-legacy-null.css';
        $emptyCss = $this->tempDir . '/result-legacy-empty.css';

        file_put_contents($falseCss, 'previous CSS');

        $results = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('legacy-false', fn() => $factory(false))
            ->addCompiler('legacy-null', fn() => $factory(null))
            ->addCompiler('legacy-empty', fn() => $factory(''))
            ->runDetailed();

        expect($results['legacy-false']['time'])->toContain('Error: Compiler legacy-false returned an unsupported result of type bool.')
            ->and($results['legacy-false']['statistics'])->toBeNull()
            ->and(file_get_contents($falseCss))->toBe('previous CSS')
            ->and($results['legacy-null']['time'])->toContain('Error: Compiler legacy-null returned an unsupported result of type null.')
            ->and($results['legacy-null']['statistics'])->toBeNull()
            ->and($nullCss)->not->toBeFile()
            ->and($results['legacy-empty']['time'])->toBeFloat()
            ->and($results['legacy-empty']['size'])->toBe(0.0)
            ->and(file_get_contents($emptyCss))->toBe('');
    });

    test('warmup runs through compiler adapter', function () {
        $runner = new BenchmarkRunner();
        $runner->setCode('.test { color: red; }');
        $runner->setRuns(1);
        $runner->setWarmupRuns(2);
        $runner->setOutputDir($this->tempDir);
        $mockAdapter = $this->mockAdapter;

        $runner->addCompiler('warmup-string-test', fn() => $mockAdapter);
        $runner->run();

        expect($mockAdapter->warmupCount)->toBe(2);
    });

    test('runs the compiler lifecycle for each benchmark mode', function (?BenchmarkMode $mode, int $warmups, array $expected) {
        $events = new ArrayObject();
        $runner = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(2)
            ->setWarmupRuns($warmups)
            ->setOutputDir($this->tempDir)
            ->addCompiler('lifecycle', recordingCompilerFactory($events));

        if ($mode !== null) {
            $runner->setMode($mode);
        }

        expect($runner->run()['lifecycle']['time'])->toBeFloat()
            ->and($events->getArrayCopy())->toBe($expected);
    })->with([
        'default warm'        => [null, 1, ['create', 'warmup', 'compile', 'compile', 'close']],
        'warm'                => [BenchmarkMode::Warm, 1, ['create', 'warmup', 'compile', 'compile', 'close']],
        'warm without warmup' => [BenchmarkMode::Warm, 0, ['create', 'compile', 'compile', 'close']],
        'cold'                => [BenchmarkMode::Cold, 1, ['create', 'warmup', 'close', 'create', 'compile', 'close', 'create', 'compile', 'close']],
        'cold without warmup' => [BenchmarkMode::Cold, 0, ['create', 'compile', 'close', 'create', 'compile', 'close']],
    ]);

    test('closes the instance after a failure and continues with the next compiler', function (BenchmarkMode $mode, string $failure) {
        $events  = new ArrayObject();
        $results = (new BenchmarkRunner())
            ->setMode($mode)
            ->setCode('.test { color: red; }')
            ->setRuns(2)
            ->setWarmupRuns($failure === 'warmup' ? 1 : 0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('failing', recordingCompilerFactory($events, $failure))
            ->addCompiler('next', fn() => $this->mockAdapter)
            ->run();

        expect($results['failing']['time'])->toBe("Error: $failure failed")
            ->and($results['next']['time'])->toBeFloat()
            ->and($events->getArrayCopy())->toBe(['create', $failure, 'close']);
    })->with([BenchmarkMode::Cold, BenchmarkMode::Warm])->with(['warmup', 'compile']);

    test('releases a legacy compiler after each cold call', function () {
        $events = new ArrayObject();
        $result = (new BenchmarkRunner())
            ->setMode(BenchmarkMode::Cold)
            ->setCode('.test { color: red; }')
            ->setRuns(2)
            ->setWarmupRuns(1)
            ->setOutputDir($this->tempDir)
            ->addCompiler('legacy', fn() => new readonly class ($events) {
                public function __construct(private ArrayObject $events)
                {
                    $this->events[] = 'create';
                }

                public function compileString(string $code): string
                {
                    $this->events[] = 'compile';

                    return $code;
                }

                public function __destruct()
                {
                    $this->events[] = 'destroy';
                }
            })
            ->run()['legacy'];

        expect($result['time'])->toBeFloat()
            ->and($events->getArrayCopy())->toBe(array_merge(...array_fill(0, 3, ['create', 'compile', 'destroy'])));
    });

    test('adapter can compile source file and save sourcemap', function () {
        $runner     = new BenchmarkRunner();
        $sourceFile = $this->tempDir . '/input.scss';

        file_put_contents($sourceFile, '.test { color: red; }');

        $runner->setSourceFile($sourceFile);
        $runner->setSourceMaps(true);
        $runner->setRuns(2);
        $runner->setWarmupRuns(2);
        $runner->setOutputDir($this->tempDir);

        $mockCompiler = new class implements CompilerAdapterInterface {
            public int $warmupCount = 0;

            public array $compileInputs = [];

            public function warmup(?string $code, ?string $sourceFile): void
            {
                $this->warmupCount++;
            }

            public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
            {
                $this->compileInputs[] = [$code, $sourceFile, $includeSourceMap];

                $call = count($this->compileInputs);

                return new CompilationResult(
                    ".test-$call { color: green; }",
                    $includeSourceMap ? '{"sources": ["input.scss"], "call": ' . $call . '}' : null,
                );
            }
        };

        $runner->addCompiler('file-object-compiler', fn() => $mockCompiler);

        $results = $runner->run();

        expect($mockCompiler->warmupCount)->toBe(2)
            ->and($mockCompiler->compileInputs)->toBe([[null, $sourceFile, true], [null, $sourceFile, true]])
            ->and($results['file-object-compiler']['time'])->toBeFloat()
            ->and($results['file-object-compiler']['sourceMap'])->toBe('Saved after timing')
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-file-object-compiler.css'))
            ->toBe('.test-2 { color: green; }')
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-file-object-compiler.css.map'))
            ->toBe('{"sources": ["input.scss"], "call": 2}');
    });

    test('adapter supports plain css results without sourcemap', function () {
        $runner     = new BenchmarkRunner();
        $sourceFile = $this->tempDir . '/input.scss';

        file_put_contents($sourceFile, '.test { color: red; }');

        $runner
            ->setSourceFile($sourceFile)
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('file-string-compiler', fn() => new class implements CompilerAdapterInterface {
                public function warmup(?string $code, ?string $sourceFile): void {}

                public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
                {
                    return new CompilationResult('.test { color: black; }');
                }
            });

        $results = $runner->run();

        expect($results)->toHaveKey('file-string-compiler')
            ->and($this->tempDir . DIRECTORY_SEPARATOR . 'result-file-string-compiler.css')->toBeFile()
            ->and($this->tempDir . DIRECTORY_SEPARATOR . 'result-file-string-compiler.css.map')->not->toBeFile()
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-file-string-compiler.css'))
            ->toContain('color: black');
    });

    test('processTimes trims outliers correctly', function () {
        $runner     = new BenchmarkRunner();
        $reflection = new ReflectionMethod($runner, 'processTimes');

        $times = [0.1, 0.2, 0.3, 0.4, 0.5, 1.0, 2.0];
        $runner->setTrimCount(2);

        $result = $reflection->invoke($runner, $times);

        expect($result)->toBe([0.3, 0.4, 0.5]);
    });

    test('processTimes returns empty array when given empty array', function () {
        $runner     = new BenchmarkRunner();
        $reflection = new ReflectionMethod($runner, 'processTimes');
        $result     = $reflection->invoke($runner, []);

        expect($result)->toBe([]);
    });

    test('reports all measured times and keeps time as the trimmed mean in seconds', function () {
        $result = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(5)
            ->setTrimCount(2)
            ->setWarmupRuns(2)
            ->setOutputDir($this->tempDir)
            ->addCompiler('detailed', fn() => $this->mockAdapter)
            ->runDetailed()['detailed'];

        $samples = $result['samplesSeconds'];

        sort($samples);

        expect($this->mockAdapter->warmupCount)->toBe(2)
            ->and($samples)->toHaveCount(5)
            ->and($result['statistics']['count'])->toBe(5)
            ->and($result['time'])->toBe($samples[2])
            ->and($result['statistics']['medianMs'])->toBe($samples[2] * 1000.0)
            ->and($result['statistics']['meanMs'])->toBe(array_sum($samples) / 5 * 1000.0)
            ->and($result['statistics']['p95Ms'])->toBe($samples[4] * 1000.0);
    });

    test('keeps completed samples but omits statistics when a series fails', function () {
        $result = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(3)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('failing', fn() => new class {
                private int $calls = 0;

                public function compileString(string $code): string
                {
                    if (++$this->calls === 2) {
                        throw new RuntimeException('Second compilation failed');
                    }

                    return $code;
                }
            })
            ->runDetailed()['failing'];

        expect($result['time'])->toBe('Error: Second compilation failed')
            ->and($result['samplesSeconds'])->toHaveCount(1)
            ->and($result['statistics'])->toBeNull();
    });

    test('excludes allocations made only during warmup from the PHP peak increase', function () {
        $adapter = new class (1024 ** 2) implements CompilerAdapterInterface {
            public int $warmupBytes = 0;

            public function __construct(private readonly int $outputBytes) {}

            public function warmup(?string $code, ?string $sourceFile): void
            {
                $buffer = str_repeat('w', $this->outputBytes * 8);
                $this->warmupBytes = strlen($buffer);
            }

            public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
            {
                return new CompilationResult(str_pad('/* output */', $this->outputBytes));
            }
        };

        $result = (new BenchmarkRunner())
            ->setRuns(2)
            ->setWarmupRuns(1)
            ->setSaveArtifacts(false)
            ->addCompiler('warmup-allocation', fn() => $adapter)
            ->run()['warmup-allocation'];

        expect($adapter->warmupBytes)->toBe(8 * 1024 ** 2)
            ->and($result['memory'])->toBeGreaterThanOrEqual(1.0)
            ->and($result['memory'])->toBeLessThan(6.0);
    });

    test('releases the previous CSS and source map before the next timed call', function (bool $verifyCssStability) {
        $entryUsage = new ArrayObject();

        $runner = (new BenchmarkRunner())
            ->setWarmupRuns(0)
            ->setSourceMaps(true)
            ->setSaveArtifacts(false)
            ->setVerifyCssStability($verifyCssStability)
            ->addCompiler('large-output', fn() => new readonly class ($entryUsage) implements CompilerAdapterInterface {
                public function __construct(private ArrayObject $entryUsage) {}

                public function warmup(?string $code, ?string $sourceFile): void {}

                public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
                {
                    $this->entryUsage[] = memory_get_usage();

                    return new CompilationResult(str_pad('/* output */', 2 * 1024 ** 2), str_pad('{"version":3}', 1024 ** 2));
                }
            });

        $single = $runner->setRuns(1)->run()['large-output'];
        $result = $runner->setRuns(3)->run()['large-output'];
        $usage  = $entryUsage->getArrayCopy();

        expect($result['time'])->toBeFloat()
            ->and($usage)->toHaveCount(4)
            ->and(max($usage) - min($usage))->toBeLessThan(512 * 1024)
            ->and($result['memory'])->toBeGreaterThanOrEqual(3.0)
            ->and(abs($result['memory'] - $single['memory']))->toBeLessThan(0.5);
    })->with([false, true]);

    test('counts compiler creation only when it happens during the measured series', function (BenchmarkMode $mode, float $minimum, float $maximum) {
        $result = (new BenchmarkRunner())
            ->setMode($mode)
            ->setCode('.test { color: red; }')
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setSaveArtifacts(false)
            ->addCompiler('factory-allocation', fn() => new readonly class (2 * 1024 ** 2) {
                private string $workspace;

                public function __construct(int $bufferSize)
                {
                    $this->workspace = str_repeat('x', $bufferSize);
                }

                public function compileString(string $code): string
                {
                    return $code . '/* ' . strlen($this->workspace) . ' */';
                }
            })
            ->run()['factory-allocation'];

        expect($result['memory'])->toBeGreaterThanOrEqual($minimum)->toBeLessThan($maximum);
    })->with([
        'cold' => [BenchmarkMode::Cold, 2.0, 6.0],
        'warm' => [BenchmarkMode::Warm, 0.0, 0.5],
    ]);

    test('reports the run configuration and fingerprints both configured inputs', function () {
        $file         = $this->tempDir . '/fixture.scss';
        $fileContents = '.file { content: "цвет"; }' . "\r\n";
        $code         = '.string { color: blue; }';

        file_put_contents($file, $fileContents);

        $report = (new BenchmarkRunner())
            ->setMode(BenchmarkMode::Cold)
            ->setWarmupRuns(1)
            ->setRuns(4)
            ->setTrimCount(3)
            ->setSourceFile($file)
            ->setCode($code)
            ->setOutputDir($this->tempDir)
            ->addCompiler('test/compiler', fn() => new class {
                public function compileFile(string $path): string
                {
                    return file_get_contents($path);
                }
            })
            ->runReport([
                'test/compiler' => ['version' => '2.1.0', 'outputStyle' => 'expanded'],
                'other/compiler' => ['version' => '1.0'],
            ]);

        expect($report['conditions'])->toMatchArray([
            'phpVersion'          => PHP_VERSION,
            'phpSapi'             => PHP_SAPI,
            'mode'                => 'cold',
            'sourceMaps'          => false,
            'seriesPerCompiler'   => 1,
            'warmupsPerSeries'    => 1,
            'samplesPerSeries'    => 4,
            'operationsPerSample' => 1,
            'requestedTrimPerEnd' => 3,
            'plannedTrimPerEnd'   => 1,
        ])
            ->and($report['conditions']['os'])->not->toBeEmpty()
            ->and($report['inputs'])->toBe([
                'file'   => ['name' => 'fixture.scss', 'bytes' => strlen($fileContents), 'sha256' => hash('sha256', $fileContents)],
                'string' => ['bytes' => strlen($code), 'sha256' => hash('sha256', $code)],
            ])
            ->and($report['compilers'])->toBe(['test/compiler' => ['version' => '2.1.0', 'outputStyle' => 'expanded']])
            ->and($report['results']['test/compiler']['samplesSeconds'])->toHaveCount(4);
    });

    test('reports an unavailable file without substituting the string fingerprint', function () {
        $report = (new BenchmarkRunner())
            ->setSourceFile($this->tempDir . '/missing.scss')
            ->setCode('')
            ->runReport();

        expect($report['inputs'])->toBe([
            'file'   => ['name' => 'missing.scss', 'bytes' => null, 'sha256' => null],
            'string' => ['bytes' => 0, 'sha256' => hash('sha256', '')],
        ]);
    });

    test('reports the size of the latest CSS after overwriting the same output file', function () {
        $runner = (new BenchmarkRunner())
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('resized', fn() => new readonly class {
                public function compileString(string $code): string
                {
                    return $code;
                }
            });

        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-resized.css';

        foreach ([1, 4, 7] as $size) {
            $css    = str_repeat(' ', $size * 1024);
            $result = $runner->setCode($css)->run()['resized'];

            expect($result['time'])->toBeFloat()
                ->and($result['size'])->toBe((float) $size)
                ->and(file_get_contents($cssFile))->toBe($css);
        }
    });

    test('measures CSS and returned maps without writing runner artifacts', function (bool $existing) {
        $dir     = $existing ? $this->tempDir : $this->tempDir . '/unused';
        $cssFile = $dir . DIRECTORY_SEPARATOR . 'result-no-write.css';
        $mapFile = $cssFile . '.map';

        if ($existing) {
            file_put_contents($cssFile, 'old css');
            file_put_contents($mapFile, 'old map');
        }

        $report = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setSaveArtifacts(false)
            ->setVerifyCssStability(true)
            ->setSourceMaps(true)
            ->setRuns(2)
            ->setWarmupRuns(0)
            ->setOutputDir($dir)
            ->addCompiler('no-write', fn() => $this->mockAdapterWithSourceMap)
            ->runReport();

        $result = $report['results']['no-write'];

        expect($result['time'])->toBeFloat()
            ->and($result['size'])->toBe(strlen('.test { color: orange; }') / 1024.0)
            ->and($result['sourceMap'])->toBe('Returned without saving')
            ->and($result['statistics']['count'])->toBe(2)
            ->and($this->mockAdapterWithSourceMap->sourceMapRequests)->toBe([true, true])
            ->and(ReportGenerator::formatReport($report))->toContain(
                '| Save runner artifacts | No |',
                '| Verify CSS stability | Yes |',
                '| Returned without saving |',
            );

        if ($existing) {
            expect(file_get_contents($cssFile))->toBe('old css')
                ->and(file_get_contents($mapFile))->toBe('old map');
        } else {
            expect(is_dir($dir))->toBeFalse();
        }
    })->with([true, false]);

    test('reports a CSS write failure even when an output path already exists', function () {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-blocked.css';

        mkdir($cssFile);

        $runner = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('blocked', fn() => $this->mockAdapter);

        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $result = $runner->runDetailed()['blocked'];
        } finally {
            restore_error_handler();
        }

        expect($result['time'])->toBe("Error: Unable to write CSS: $cssFile")
            ->and($result['size'])->toBe('N/A')
            ->and($result['statistics'])->toBeNull()
            ->and($result['samplesSeconds'])->toHaveCount(1);
    });

    test('checks CSS stability per compiler in both modes and keeps earlier artifacts on failure', function (BenchmarkMode $mode) {
        $state       = (object) ['calls' => 0];
        $existingCss = $this->tempDir . DIRECTORY_SEPARATOR . 'result-unstable.css';

        file_put_contents($existingCss, 'old css');

        $results = (new BenchmarkRunner())
            ->setMode($mode)
            ->setCode('.test { color: red; }')
            ->setVerifyCssStability(true)
            ->setRuns(3)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('unstable', fn() => new readonly class ($state) {
                public function __construct(private stdClass $state) {}

                public function compileString(string $code): string
                {
                    return $code . str_repeat(' ', ++$this->state->calls);
                }
            })
            ->addCompiler('blue', fn() => clone $this->mockAdapter)
            ->addCompiler('orange', fn() => clone $this->mockAdapterWithSourceMap)
            ->runDetailed();

        expect($results['unstable']['time'])->toBe('Error: CSS output changed at sample 2')
            ->and($results['unstable']['samplesSeconds'])->toHaveCount(2)
            ->and($results['unstable']['statistics'])->toBeNull()
            ->and(file_get_contents($existingCss))->toBe('old css')
            ->and($results['blue']['time'])->toBeFloat()
            ->and($results['orange']['time'])->toBeFloat()
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-blue.css'))->toContain('blue')
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-orange.css'))->toContain('orange');
    })->with([BenchmarkMode::Cold, BenchmarkMode::Warm]);

    test('ignores warmup CSS and map variations when checking stability', function () {
        $result = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setSourceMaps(true)
            ->setVerifyCssStability(true)
            ->setRuns(2)
            ->setWarmupRuns(1)
            ->setOutputDir($this->tempDir)
            ->addCompiler('varying-map', fn() => new class implements CompilerAdapterInterface {
                private int $calls = 0;

                public function warmup(?string $code, ?string $sourceFile): void
                {
                    $this->compile('.warmup { color: blue; }', $sourceFile);
                }

                public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
                {
                    return new CompilationResult($code ?? '', '{"sample": ' . ++$this->calls . '}');
                }
            })
            ->run()['varying-map'];

        expect($result['time'])->toBeFloat()
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-varying-map.css.map'))
            ->toBe('{"sample": 3}');
    });

    test('keeps legacy compiler bridge for result objects', function () {
        $runner = new BenchmarkRunner();
        $runner->setCode('.test { color: red; }');
        $runner->setRuns(1);
        $runner->setWarmupRuns(0);
        $runner->setSourceMaps(true);
        $runner->setOutputDir($this->tempDir);
        $runner->addCompiler('object-compiler', fn() => $this->mockLegacyCompilerWithResultObject);

        $results = $runner->run();

        expect($results['object-compiler']['sourceMap'])->toBe('Saved after timing')
            ->and($this->tempDir . DIRECTORY_SEPARATOR . 'result-object-compiler.css')->toBeFile()
            ->and(file_get_contents($this->tempDir . DIRECTORY_SEPARATOR . 'result-object-compiler.css.map'))
            ->toBe('{"sources": ["test.scss"]}');
    });

    test('uses the requested sourcemap mode for every timed call regardless of existing files', function (bool $enabled) {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-object-compiler.css';
        $mapFile = $cssFile . '.map';
        $runner  = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setSourceMaps($enabled)
            ->setRuns(3)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('object-compiler', fn() => $this->mockAdapterWithSourceMap);

        $runner->run();

        expect(is_file($mapFile))->toBe($enabled);

        file_put_contents($cssFile, 'old css');
        file_put_contents($mapFile, '{"sources": ["cached.scss"]}');

        $result = $runner->run()['object-compiler'];

        expect($result['time'])->toBeFloat()
            ->and($this->mockAdapterWithSourceMap->sourceMapRequests)->toBe(array_fill(0, 6, $enabled))
            ->and(file_get_contents($cssFile))->toBe('.test { color: orange; }')
            ->and(is_file($mapFile))->toBe($enabled);

        if ($enabled) {
            expect(file_get_contents($mapFile))->toBe('{"sources": ["test.scss"]}');
        }
    })->with([false, true]);

    test('keeps the default series free of maps', function () {
        $runner = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setRuns(2)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('object-compiler', fn() => $this->mockAdapterWithSourceMap);

        $result = $runner->run()['object-compiler'];

        expect($this->mockAdapterWithSourceMap->sourceMapRequests)->toBe([false, false])
            ->and(array_keys($result))->toBe(['time', 'size', 'memory'])
            ->and($this->tempDir . DIRECTORY_SEPARATOR . 'result-object-compiler.css.map')->not->toBeFile();
    });

    test('reports unavailable maps and compiler-managed map writes', function (bool $saveArtifacts) {
        $mapFile   = $this->tempDir . DIRECTORY_SEPARATOR . 'result-writes-map.css.map';
        $staleMap  = $this->tempDir . DIRECTORY_SEPARATOR . 'result-no-map.css.map';
        $failedMap = $this->tempDir . DIRECTORY_SEPARATOR . 'result-failing.css.map';

        file_put_contents($mapFile, 'old compiler map');
        file_put_contents($staleMap, 'old map');
        file_put_contents($failedMap, 'old map from successful compilation');

        $results = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setSourceMaps(true)
            ->setSaveArtifacts($saveArtifacts)
            ->setRuns(2)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('no-map', fn() => $this->mockAdapter)
            ->addCompiler('failing', fn() => $this->mockFailingAdapter)
            ->addCompiler('writes-map', fn() => new readonly class ($mapFile) {
                public function __construct(private string $mapFile) {}

                public function compileString(string $code): string
                {
                    file_put_contents($this->mapFile, '{"sources": ["test.scss"]}');

                    return $code;
                }
            }, writesSourceMap: true)
            ->run();

        expect($results['no-map']['time'])->toBe('N/A')
            ->and($results['no-map']['sourceMap'])->toBe('Unavailable')
            ->and($results['failing']['sourceMap'])->toBe('N/A')
            ->and($results['writes-map']['time'])->toBeFloat()
            ->and($results['writes-map']['sourceMap'])->toBe('Written during compilation')
            ->and(file_get_contents($failedMap))->toBe('old map from successful compilation')
            ->and(is_file($staleMap))->toBe(! $saveArtifacts)
            ->and(file_get_contents($mapFile))->toBe('{"sources": ["test.scss"]}')
            ->and(is_file($this->tempDir . DIRECTORY_SEPARATOR . 'result-writes-map.css'))->toBe($saveArtifacts)
            ->and(ReportGenerator::formatTable($results))->toContain('| Source map |', '| Unavailable |', '| Written during compilation |');
    })->with([true, false]);

    test('excludes time if any measured call fails to return a requested map', function () {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-partial-map.css';
        $mapFile = $cssFile . '.map';

        file_put_contents($mapFile, 'old map');

        $result = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setSourceMaps(true)
            ->setRuns(2)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('partial-map', fn() => new class implements CompilerAdapterInterface {
                private int $calls = 0;

                public function warmup(?string $code, ?string $sourceFile): void {}

                public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
                {
                    return new CompilationResult($code ?? '', ++$this->calls === 1 ? null : '{"sources": ["test.scss"]}');
                }
            })
            ->runDetailed()['partial-map'];

        expect($result['time'])->toBe('N/A')
            ->and($result['sourceMap'])->toBe('Unavailable')
            ->and($result['samplesSeconds'])->toHaveCount(2)
            ->and($result['statistics'])->toBeNull()
            ->and(file_get_contents($cssFile))->toBe('.test { color: red; }')
            ->and($mapFile)->not->toBeFile();
    });

    test('reports a stale sourcemap removal failure before replacing CSS', function () {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-blocked-map.css';
        $mapFile = $cssFile . '.map';

        file_put_contents($cssFile, 'previous CSS');

        mkdir($mapFile);

        $runner = (new BenchmarkRunner())
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('blocked-map', fn() => $this->mockAdapter);

        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            $result = $runner->runDetailed()['blocked-map'];
        } finally {
            restore_error_handler();
        }

        expect($result['time'])->toBe("Error: Unable to remove stale source map: $mapFile")
            ->and($result['samplesSeconds'])->toHaveCount(1)
            ->and($result['statistics'])->toBeNull()
            ->and(file_get_contents($cssFile))->toBe('previous CSS')
            ->and(is_dir($mapFile))->toBeTrue();
    });

    test('preserves the previous CSS and map when replacing CSS fails', function (string $failure) {
        $cssFile  = $this->tempDir . DIRECTORY_SEPARATOR . 'result-protected.css';
        $mapFile  = $cssFile . '.map';
        $fallback = $this->tempDir . '/fallback';

        file_put_contents($cssFile, 'previous CSS');
        file_put_contents($mapFile, 'previous map');

        mkdir($fallback);

        $runner = (new BenchmarkRunner())
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('protected', fn() => $this->mockAdapter);

        match ($failure) {
            'temporary creation', 'temporary fallback' => FileFailures::$temporaryDirectory = realpath($this->tempDir),
            'temporary write' => FileFailures::$failWrite = true,
            'map move'        => FileFailures::$movePath = $mapFile,
            'CSS replacement' => FileFailures::$replacePath = realpath($cssFile),
        };

        FileFailures::$fallbackDirectory = $failure === 'temporary fallback' ? realpath($fallback) : null;

        try {
            $result = $runner->runDetailed()['protected'];
        } finally {
            FileFailures::$temporaryDirectory = null;
            FileFailures::$fallbackDirectory  = null;
            FileFailures::$failWrite          = false;
            FileFailures::$movePath           = null;
            FileFailures::$replacePath        = null;
        }

        $message = $failure === 'map move'
            ? "Error: Unable to remove stale source map: $mapFile"
            : "Error: Unable to write CSS: $cssFile";

        expect($result['time'])->toBe($message)
            ->and($result['statistics'])->toBeNull()
            ->and(file_get_contents($cssFile))->toBe('previous CSS')
            ->and(file_get_contents($mapFile))->toBe('previous map')
            ->and(scandir($this->tempDir))->toBe(['.', '..', 'fallback', 'result-protected.css', 'result-protected.css.map'])
            ->and(scandir($fallback))->toBe(['.', '..']);
    })->with(['temporary creation', 'temporary fallback', 'temporary write', 'map move', 'CSS replacement']);

    test('preserves the stale sourcemap when the CSS path is a directory', function () {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-blocked-css.css';
        $mapFile = $cssFile . '.map';

        mkdir($cssFile);

        file_put_contents($mapFile, 'previous map');

        $result = (new BenchmarkRunner())
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('blocked-css', fn() => $this->mockAdapter)
            ->run()['blocked-css'];

        expect($result['time'])->toBe("Error: Unable to write CSS: $cssFile")
            ->and(is_dir($cssFile))->toBeTrue()
            ->and(file_get_contents($mapFile))->toBe('previous map');
    });

    test('does not discard the map when the previous CSS is read-only', function () {
        $cssFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-read-only.css';
        $mapFile = $cssFile . '.map';

        file_put_contents($cssFile, 'previous CSS');
        file_put_contents($mapFile, 'previous map');

        chmod($cssFile, 0444);

        try {
            $result = (new BenchmarkRunner())
                ->setRuns(1)
                ->setWarmupRuns(0)
                ->setOutputDir($this->tempDir)
                ->addCompiler('read-only', fn() => $this->mockAdapter)
                ->run()['read-only'];
        } finally {
            chmod($cssFile, 0666);
        }

        expect($result['time'])->toBe("Error: Unable to write CSS: $cssFile")
            ->and(file_get_contents($cssFile))->toBe('previous CSS')
            ->and(file_get_contents($mapFile))->toBe('previous map');
    })->onlyOnWindows();

    test('reports a failed sourcemap write in map mode', function () {
        $mapFile = $this->tempDir . DIRECTORY_SEPARATOR . 'result-object-compiler.css.map';

        mkdir($mapFile);

        $runner = (new BenchmarkRunner())
            ->setCode('.test { color: red; }')
            ->setSourceMaps(true)
            ->setRuns(1)
            ->setWarmupRuns(0)
            ->setOutputDir($this->tempDir)
            ->addCompiler('object-compiler', fn() => $this->mockAdapterWithSourceMap);

        set_error_handler(static fn(): bool => true, E_WARNING);

        try {
            $result = $runner->run()['object-compiler'];
        } finally {
            restore_error_handler();
        }

        expect($result['time'])->toContain('Unable to write source map')
            ->and($result['sourceMap'])->toBe('N/A');
    });

    test('fluent interface works correctly', function () {
        $runner = new BenchmarkRunner();
        $result = $runner
            ->setRuns(20)
            ->setWarmupRuns(3)
            ->setTrimCount(4)
            ->setOutputDir('/tmp')
            ->setCode('$var: 1;')
            ->setSourceFile('/tmp/input.scss')
            ->addCompiler('test/compiler', fn() => $this->mockAdapter);

        expect($result)->toBeInstanceOf(BenchmarkRunner::class);
    });
});

function recordingCompilerFactory(ArrayObject $events, ?string $failure = null): Closure
{
    return static fn() => new readonly class ($events, $failure) implements CloseableCompilerAdapterInterface {
        public function __construct(private ArrayObject $events, private ?string $failure)
        {
            $this->events[] = 'create';
        }

        public function warmup(?string $code, ?string $sourceFile): void
        {
            $this->events[] = 'warmup';

            if ($this->failure === 'warmup') {
                throw new RuntimeException('warmup failed');
            }
        }

        public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
        {
            $this->events[] = 'compile';

            if ($this->failure === 'compile') {
                throw new RuntimeException('compile failed');
            }

            return new CompilationResult($code ?? '');
        }

        public function close(): void
        {
            $this->events[] = 'close';
        }
    };
}
