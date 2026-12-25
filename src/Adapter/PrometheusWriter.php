<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Adapter;

use InvalidArgumentException;
use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsWriterInterface;
use PhpSoftBox\Metrics\MetricType;
use PhpSoftBox\Metrics\PrometheusDefinition;
use Prometheus\CollectorRegistry;
use Prometheus\Counter;
use Prometheus\Gauge;
use Prometheus\Histogram;
use Prometheus\RenderTextFormat;
use Prometheus\Storage\Adapter;
use RuntimeException;

use function array_combine;
use function array_keys;
use function array_pop;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function str_replace;

final class PrometheusWriter implements MetricsWriterInterface
{
    public const string CONTENT_TYPE = RenderTextFormat::MIME_TYPE;

    private readonly CollectorRegistry $registry;

    /** @var array<string, Counter|Gauge|Histogram> */
    private array $collectors = [];

    /** @param array<string, PrometheusDefinition> $definitions */
    public function __construct(
        Adapter $storage,
        private readonly array $definitions,
    ) {
        $this->registry = new CollectorRegistry($storage, false);
        $reserved       = [];
        foreach ($definitions as $name => $definition) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name) || !$definition instanceof PrometheusDefinition) {
                throw new InvalidArgumentException('Invalid metric definition.');
            }
            $suffixes = $definition->type === MetricType::Histogram ? ['', '_count', '_sum', '_bucket'] : [''];
            foreach ($suffixes as $suffix) {
                if (isset($reserved[$name . $suffix])) {
                    throw new InvalidArgumentException('Metric name conflicts with a histogram sample.');
                }
                $reserved[$name . $suffix] = true;
            }

            $help                    = str_replace('\\', '\\\\', $definition->help);
            $keys                    = array_keys($definition->labels);
            $this->collectors[$name] = match ($definition->type) {
                MetricType::Counter   => $this->registry->registerCounter('', $name, $help, $keys),
                MetricType::Gauge     => $this->registry->registerGauge('', $name, $help, $keys),
                MetricType::Histogram => $this->registry->registerHistogram('', $name, $help, $keys, $definition->buckets),
            };
        }
    }

    public function write(Metric $metric): void
    {
        $definition = $this->definitions[$metric->name] ?? null;
        if ($definition === null || $definition->type !== $metric->type) {
            throw new InvalidArgumentException('Unknown metric or unexpected metric type.');
        }
        $value = $metric->fields['value'] ?? null;
        if ((!is_int($value) && !is_float($value)) || !is_finite($value) || ($metric->type === MetricType::Counter && $value < 0)) {
            throw new InvalidArgumentException('Invalid numeric sample.');
        }
        $values    = $definition->labelValues($metric->tags);
        $collector = $this->collectors[$metric->name];
        match ($metric->type) {
            MetricType::Counter   => $collector->incBy($value, $values),
            MetricType::Gauge     => $collector->set($value, $values),
            MetricType::Histogram => $collector->observe($value, $values),
        };
    }

    /** Для хранилища отдельного приложения. При недоступности хранилища обработчик должен вернуть 503. */
    public function render(): string
    {
        $families = [];
        foreach ($this->registry->getMetricFamilySamples() as $family) {
            $definition = $this->definitions[$family->getName()] ?? null;
            if ($definition === null) {
                continue;
            }
            if ($family->getType() !== $definition->type->value || $family->getLabelNames() !== array_keys($definition->labels)) {
                throw new RuntimeException('Stored metric schema changed. Use a new storage prefix.');
            }
            // После сужения списка меток старые значения Redis не должны попадать в выдачу.
            foreach ($family->getSamples() as $sample) {
                $values = $sample->getLabelValues();
                if ($definition->type === MetricType::Histogram && $sample->getLabelNames() === ['le']) {
                    array_pop($values);
                }
                $definition->labelValues(array_combine($family->getLabelNames(), $values));
            }
            $families[] = $family;
        }

        return new RenderTextFormat()->render($families);
    }
}
