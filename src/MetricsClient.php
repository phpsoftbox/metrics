<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics;

use InvalidArgumentException;
use PhpSoftBox\Metrics\Processor\ProcessorInterface;

use function array_intersect_key;
use function array_key_exists;
use function array_merge;
use function is_finite;
use function is_numeric;
use function is_string;
use function trim;

final class MetricsClient
{
    /** @var list<MetricsWriterInterface> */
    private array $handlers = [];

    /** @var list<ProcessorInterface> */
    private array $processors = [];

    /**
     * @param array<string, list<string>> $allowedTags
     * @param array<string, string> $defaultTags
     * @param list<MetricsWriterInterface> $handlers
     * @param list<ProcessorInterface> $processors
     */
    public function __construct(
        ?MetricsWriterInterface $writer = null,
        private readonly array $allowedTags = [],
        private readonly array $defaultTags = [],
        private string $name = 'app',
        array $handlers = [],
        array $processors = [],
    ) {
        $this->name = self::channelName($name);
        if ($writer !== null) {
            $this->pushHandler($writer);
        }
        foreach ($handlers as $handler) {
            $this->pushHandler($handler);
        }
        foreach ($processors as $processor) {
            $this->pushProcessor($processor);
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function withChannel(string $name): self
    {
        $client       = clone $this;
        $client->name = self::channelName($name);

        return $client;
    }

    public function pushHandler(MetricsWriterInterface $handler): void
    {
        $this->handlers[] = $handler;
    }

    public function pushProcessor(ProcessorInterface $processor): void
    {
        $this->processors[] = $processor;
    }

    private static function channelName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Channel name cannot be empty.');
        }

        return $name;
    }

    /**
     * @param array<string, mixed> $tags
     * @param array<string, mixed> $fields
     */
    public function increment(string $metric, int|float $value = 1, array $tags = [], array $fields = []): void
    {
        if ($value < 0) {
            throw new InvalidArgumentException('A counter increment must be non-negative.');
        }
        $this->record(MetricType::Counter, $metric, $value, $tags, $fields);
    }

    /** @param array<string, mixed> $tags */
    public function gauge(string $metric, int|float $value, array $tags = []): void
    {
        $this->record(MetricType::Gauge, $metric, $value, $tags);
    }

    /** @param array<string, mixed> $tags */
    public function observe(string $metric, int|float $value, array $tags = []): void
    {
        $this->record(MetricType::Histogram, $metric, $value, $tags);
    }

    private function record(MetricType $type, string $metric, int|float $value, array $tags, array $fields = []): void
    {
        $metric = trim($metric);
        if ($metric === '' || !is_finite($value)) {
            throw new InvalidArgumentException('A metric requires a name and a finite value.');
        }
        if (array_key_exists('value', $fields)) {
            throw new InvalidArgumentException('The value field is reserved.');
        }

        $record = new Metric(
            name: $metric,
            tags: array_merge($this->defaultTags, $tags),
            fields: ['value' => (float) $value] + $fields,
            type: $type,
            channel: $this->name,
        );

        foreach ($this->processors as $processor) {
            $record = $processor($record);
        }
        // Фильтр применяется после процессоров, в том числе к добавленным ими меткам.
        $record = $record->withTags($this->filterTags($record->name, $record->tags));
        foreach ($this->handlers as $handler) {
            $handler->write($record);
        }
    }

    /**
     * @param array<string, mixed> $tags
     * @return array<string, string>
     */
    private function filterTags(string $metric, array $tags): array
    {
        $allowed = $this->allowedTags['*'] ?? [];
        if (array_key_exists($metric, $this->allowedTags)) {
            $allowed = $this->allowedTags[$metric];
        }

        if ($this->allowedTags !== []) {
            $allowedMap = [];
            foreach ($allowed as $name) {
                $allowedMap[$name] = true;
            }
            $tags = array_intersect_key($tags, $allowedMap);
        }

        $filtered = [];
        foreach ($tags as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            if (!is_string($value) && !is_numeric($value)) {
                continue;
            }
            $filtered[$key] = (string) $value;
        }

        return $filtered;
    }

}
