<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Tests;

use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsClient;
use PhpSoftBox\Metrics\MetricsWriterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(MetricsClient::class)]
#[CoversMethod(MetricsClient::class, 'increment')]
final class MetricsClientTest extends TestCase
{
    /**
     * Проверим, что поле value всегда float, даже при целочисленном инкременте (без конфликта типов в Influx).
     *
     * @see MetricsClient::increment()
     */
    #[Test]
    public function incrementWritesValueAsFloat(): void
    {
        $writer = $this->createMock(MetricsWriterInterface::class);
        $writer->expects($this->once())
            ->method('write')
            ->with($this->callback(static fn (Metric $metric): bool => $metric->fields['value'] === 1.0));

        new MetricsClient($writer)->increment('errors_total');
    }
}
