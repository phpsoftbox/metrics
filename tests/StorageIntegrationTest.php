<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Tests;

use PhpSoftBox\Metrics\Adapter\InfluxWriter;
use PhpSoftBox\Metrics\Adapter\PrometheusWriter;
use PhpSoftBox\Metrics\Configurator\MetricsFactory;
use PhpSoftBox\Metrics\MetricType;
use PhpSoftBox\Metrics\PrometheusDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Prometheus\Storage\Redis;

use function bin2hex;
use function file_get_contents;
use function getenv;
use function json_decode;
use function random_bytes;
use function urlencode;

use const JSON_THROW_ON_ERROR;

#[CoversClass(PrometheusWriter::class)]
#[CoversClass(InfluxWriter::class)]
#[CoversMethod(PrometheusWriter::class, 'render')]
#[CoversMethod(InfluxWriter::class, 'write')]
final class StorageIntegrationTest extends TestCase
{
    /** Redis и InfluxDB принимают одни измерения из канала, другой процесс читает итог. @see MetricsFactory::create() */
    #[Test]
    public function writesToTwoStorages(): void
    {
        $host = getenv('METRICS_TEST_REDIS_HOST');
        $url  = getenv('METRICS_TEST_INFLUX_URL');
        if (!$host || !$url) {
            self::markTestSkipped('Set METRICS_TEST_REDIS_HOST and METRICS_TEST_INFLUX_URL for disposable test services.');
        }
        $name        = 'probe_' . bin2hex(random_bytes(6)) . '_total';
        $definitions = [$name => new PrometheusDefinition(MetricType::Counter, 'Test events', ['route' => ['index']])];
        $exporter    = static fn () => new PrometheusWriter(new Redis(['host' => $host]), $definitions);
        $factory     = new MetricsFactory(['channels' => [
            'worker' => ['handlers' => [$exporter(),new InfluxWriter($url, database:'metrics')]],
        ]]);

        $client = $factory->create('worker');
        $client->increment($name, 2, ['route' => 'index']);
        $client->increment($name, 3, ['route' => 'index']);
        self::assertStringContainsString($name . '{route="index"} 5', $exporter()->render());

        $response = file_get_contents($url . '/query?db=metrics&q=' . urlencode('SELECT sum(value) FROM ' . $name));
        self::assertNotFalse($response);
        $json = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals(5, $json['results'][0]['series'][0]['values'][0][1]);
    }
}
