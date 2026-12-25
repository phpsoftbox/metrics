<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics;

final readonly class Metric
{
    /**
     * @param array<string, string> $tags
     * @param array<string, mixed> $fields
     */
    public function __construct(
        public string $name,
        public array $tags,
        public array $fields,
        public ?int $timestamp = null,
        public MetricType $type = MetricType::Counter,
        public string $channel = 'app',
    ) {
    }

    /** @param array<string, string> $tags */
    public function withTags(array $tags): self
    {
        return new self($this->name, $tags, $this->fields, $this->timestamp, $this->type, $this->channel);
    }
}
