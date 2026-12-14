<?php

declare(strict_types=1);

namespace Bugo\BenchmarkUtils;

enum BenchmarkMode: string
{
    case Cold = 'cold';
    case Warm = 'warm';
}
