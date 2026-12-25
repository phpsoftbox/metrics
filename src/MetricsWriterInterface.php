<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics;

interface MetricsWriterInterface
{
    public function write(Metric $metric): void;
}
