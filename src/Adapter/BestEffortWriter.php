<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Adapter;

use Closure;
use InvalidArgumentException;
use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsWriterInterface;
use Throwable;

use function hrtime;

/** Изолирует ошибки записи. Время следующей попытки хранится в текущем экземпляре. */
final class BestEffortWriter implements MetricsWriterInterface
{
    private float $retryAt = 0;

    /** @param ?Closure(Throwable): void $onFailure */
    public function __construct(
        private readonly MetricsWriterInterface $writer,
        private readonly int $retrySeconds = 5,
        private readonly ?Closure $onFailure = null,
    ) {
        if ($retrySeconds < 0) {
            throw new InvalidArgumentException('Retry interval cannot be negative.');
        }
    }

    public function write(Metric $metric): void
    {
        if (hrtime(true) < $this->retryAt) {
            return;
        }

        try {
            $this->writer->write($metric);
        } catch (Throwable $failure) {
            $this->retryAt = hrtime(true) + $this->retrySeconds * 1e9;
            if ($this->onFailure !== null) {
                try {
                    ($this->onFailure)($failure);
                } catch (Throwable) {
                    // Ошибка обработчика метрик также не должна прерывать работу приложения.
                }
            }
        }
    }
}
