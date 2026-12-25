<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Tests;

use InvalidArgumentException;
use PhpSoftBox\Metrics\Adapter\PrometheusWriter;
use PhpSoftBox\Metrics\Configurator\MetricsFactory;
use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsClient;
use PhpSoftBox\Metrics\MetricType;
use PhpSoftBox\Metrics\PrometheusDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Prometheus\Storage\InMemory;

use const INF;
use const NAN;

#[CoversClass(PrometheusWriter::class)]
#[CoversClass(PrometheusDefinition::class)]
#[CoversMethod(PrometheusWriter::class, 'write')]
#[CoversMethod(PrometheusWriter::class, 'render')]
final class PrometheusWriterTest extends TestCase
{
    /** Два клиента используют одинаковый порядок меток и общие накопленные значения. @see PrometheusWriter::render() */
    #[Test]
    public function exportsSharedCountersGaugesAndHistogram(): void
    {
        $storage     = new InMemory();
        $definitions = [
            'events_total'     => new PrometheusDefinition(MetricType::Counter, 'Events', ['op' => ['read'], 'code' => ['200']]),
            'pending'          => new PrometheusDefinition(MetricType::Gauge, 'Pending'),
            'duration_seconds' => new PrometheusDefinition(MetricType::Histogram, 'Latency', [], [0.1, 1]),
        ];
        $factory = new MetricsFactory(['writer' => ['type' => 'prometheus','storage' => $storage,'definitions' => $definitions]]);

        $first  = $factory->create();
        $second = $factory->create();
        $first->increment('events_total', 1, ['op' => 'read','code' => 200]);
        $second->increment('events_total', 2, ['code' => 200,'op' => 'read']);
        $first->gauge('pending', 7);
        $second->gauge('pending', 0);
        $first->observe('duration_seconds', 0.1);
        $second->observe('duration_seconds', 0.5);

        $text = new PrometheusWriter($storage, $definitions)->render();

        self::assertStringContainsString('events_total{op="read",code="200"} 3', $text);
        self::assertStringContainsString('pending 0', $text);
        self::assertStringContainsString('duration_seconds_bucket{le="0.1"} 1', $text);
        self::assertStringContainsString('duration_seconds_count 2', $text);
        self::assertStringContainsString('duration_seconds_sum 0.6', $text);
    }

    public static function invalidSamples(): iterable
    {
        yield 'имя' => ['unregistered', MetricType::Counter, 1, ['op' => 'read']];
        yield 'тип' => ['events_total', MetricType::Gauge, 1, ['op' => 'read']];
        yield 'неизвестное значение' => ['events_total', MetricType::Counter, 1, ['op' => 'unknown']];
        yield 'лишняя метка' => ['events_total', MetricType::Counter, 1, ['op' => 'read','id' => '42']];
        yield 'пропущенная метка' => ['events_total', MetricType::Counter, 1, []];
        yield 'отрицательное приращение' => ['events_total', MetricType::Counter, -1, ['op' => 'read']];
        yield 'бесконечность' => ['events_total', MetricType::Counter, INF, ['op' => 'read']];
        yield 'не число' => ['events_total', MetricType::Counter, NAN, ['op' => 'read']];
    }

    /** Неизвестные ряды и некорректные числа отклоняются до записи. @see PrometheusWriter::write() */
    #[Test]
    #[DataProvider('invalidSamples')]
    public function rejectsInvalidSamples(string $name, MetricType $type, float $value, array $tags): void
    {
        $writer = new PrometheusWriter(new InMemory(), [
            'events_total' => new PrometheusDefinition(MetricType::Counter, 'Events', ['op' => ['read']]),
        ]);
        $this->expectException(InvalidArgumentException::class);
        $writer->write(new Metric($name, $tags, ['value' => $value], type:$type));
    }

    /** Разные типы не могут публиковать одну и ту же строку гистограммы. @see PrometheusWriter::__construct() */
    #[Test]
    public function forbidsHistogramNameCollisions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PrometheusWriter(new InMemory(), [
            'latency_count' => new PrometheusDefinition(MetricType::Gauge, 'Pending'),
            'latency'       => new PrometheusDefinition(MetricType::Histogram, 'Latency'),
        ]);
    }

    /** В гистограмме требуются строго возрастающие границы. @see PrometheusDefinition::__construct() */
    #[Test]
    public function rejectsDuplicateBuckets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PrometheusDefinition(MetricType::Histogram, 'Latency', [], [1,1]);
    }

    /** При выгрузке пропускаются чужие семейства метрик. @see PrometheusWriter::render() */
    #[Test]
    public function exportsOnlySelectedFamilies(): void
    {
        $storage = new InMemory();

        $writer = new PrometheusWriter($storage, ['queue' => new PrometheusDefinition(MetricType::Gauge, 'Pending')]);

        new MetricsClient($writer)->gauge('queue', 1);
        self::assertStringNotContainsString('queue', new PrometheusWriter($storage, [])->render());
    }

    /** Старые значения Redis не выходят в текст после изменения схемы. @see PrometheusWriter::render() */
    #[Test]
    public function rejectsStaleLabelValues(): void
    {
        $storage = new InMemory();

        $writer = new PrometheusWriter($storage, ['queue' => new PrometheusDefinition(MetricType::Gauge, 'Pending', ['job' => ['old']])]);

        new MetricsClient($writer)->gauge('queue', 1, ['job' => 'old']);
        $this->expectException(InvalidArgumentException::class);
        new PrometheusWriter($storage, ['queue' => new PrometheusDefinition(MetricType::Gauge, 'Pending', ['job' => ['new']])])->render();
    }
}
