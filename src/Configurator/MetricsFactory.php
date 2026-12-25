<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Configurator;

use InvalidArgumentException;
use PhpSoftBox\Metrics\Adapter\BestEffortWriter;
use PhpSoftBox\Metrics\Adapter\CompositeWriter;
use PhpSoftBox\Metrics\Adapter\InfluxWriter;
use PhpSoftBox\Metrics\Adapter\NullWriter;
use PhpSoftBox\Metrics\Adapter\PrometheusWriter;
use PhpSoftBox\Metrics\MetricsClient;
use PhpSoftBox\Metrics\MetricsWriterInterface;

use function array_map;
use function is_array;
use function is_string;

final class MetricsFactory implements MetricsFactoryInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config = [],
    ) {
    }

    public function create(string $channel = 'app'): MetricsClient
    {
        $channels = $this->config['channels'] ?? null;
        if ($channels !== null && !isset($channels[$channel])) {
            throw new InvalidArgumentException('Unknown metrics channel.');
        }
        $config = $channels[$channel] ?? $this->config;
        if (isset($config['handlers'], $config['writer'])) {
            throw new InvalidArgumentException('Use handlers or a single writer.');
        }
        $handlers = $config['handlers'] ?? [$config['writer'] ?? 'null'];

        return new MetricsClient(
            allowedTags: $config['allowed_tags'] ?? $this->config['allowed_tags'] ?? [],
            defaultTags: $config['default_tags'] ?? $this->config['default_tags'] ?? [],
            name: $config['name'] ?? $channel,
            handlers: $this->createWriters($handlers),
            processors: $config['processors'] ?? [],
        );
    }

    /**
     * @param array<string, mixed>|MetricsWriterInterface|string $config
     */
    private function createWriter(array|MetricsWriterInterface|string $config): MetricsWriterInterface
    {
        if ($config instanceof MetricsWriterInterface) {
            return $config;
        }

        if (is_string($config)) {
            $config = ['type' => $config];
        }

        if (!is_array($config)) {
            throw new InvalidArgumentException('Metrics writer config must be array, string or MetricsWriterInterface.');
        }

        $type = (string) ($config['type'] ?? 'null');

        return match ($type) {
            'null'       => new NullWriter(),
            'prometheus' => new PrometheusWriter(
                $config['storage'] ?? throw new InvalidArgumentException('Prometheus storage is required.'),
                $config['definitions'] ?? throw new InvalidArgumentException('Prometheus definitions are required.'),
            ),
            'best_effort' => new BestEffortWriter(
                $this->createWriter($config['writer'] ?? throw new InvalidArgumentException('A target writer is required.')),
                (int) ($config['retry_seconds'] ?? 5),
                $config['on_failure'] ?? null,
            ),
            'influx' => new InfluxWriter(
                baseUrl: (string) ($config['base_url'] ?? $config['baseUrl'] ?? ''),
                token: $config['token'] ?? null,
                org: $config['org'] ?? null,
                bucket: $config['bucket'] ?? null,
                database: $config['database'] ?? null,
                timeout: (int) ($config['timeout'] ?? 2),
                verifyPeer: (bool) ($config['verify_peer'] ?? $config['verifyPeer'] ?? true),
                username: $config['username'] ?? null,
                password: $config['password'] ?? null,
            ),
            'composite' => new CompositeWriter(
                writers: $this->createWriters((array) ($config['writers'] ?? [])),
                ignoreErrors: (bool) ($config['ignore_errors'] ?? $config['ignoreErrors'] ?? false),
            ),
            default => throw new InvalidArgumentException('Unknown metrics writer type: ' . $type),
        };
    }

    /**
     * @param array<int, mixed> $configs
     * @return list<MetricsWriterInterface>
     */
    private function createWriters(array $configs): array
    {
        return array_map(function ($entry): MetricsWriterInterface {
            return $this->createWriter($entry);
        }, $configs);
    }
}
