<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Processor;

use PhpSoftBox\Metrics\Metric;

interface ProcessorInterface
{
    public function __invoke(Metric $metric): Metric;
}
