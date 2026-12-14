<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

interface CompilerAdapterInterface
{
    public function warmup(?string $code, ?string $sourceFile): void;

    /**
     * Use the requested source map mode for compilation and return the map when available.
     * The runner passes the same flag to all timed calls in a series.
     */
    public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult;
}
