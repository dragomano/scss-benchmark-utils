<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

interface CloseableCompilerAdapterInterface extends CompilerAdapterInterface
{
    public function close(): void;
}
