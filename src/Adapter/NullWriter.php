<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Adapter;

use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsWriterInterface;

final class NullWriter implements MetricsWriterInterface
{
    public function write(Metric $metric): void
    {
    }
}
