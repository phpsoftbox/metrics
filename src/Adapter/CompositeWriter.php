<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Adapter;

use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsWriterInterface;
use Throwable;

final class CompositeWriter implements MetricsWriterInterface
{
    /**
     * @param list<MetricsWriterInterface> $writers
     */
    public function __construct(
        private readonly array $writers,
        private readonly bool $ignoreErrors = false,
    ) {
    }

    public function write(Metric $metric): void
    {
        foreach ($this->writers as $writer) {
            try {
                $writer->write($metric);
            } catch (Throwable $exception) {
                if (!$this->ignoreErrors) {
                    throw $exception;
                }
            }
        }
    }
}
