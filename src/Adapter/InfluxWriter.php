<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Adapter;

use InvalidArgumentException;
use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsWriterInterface;
use RuntimeException;
use SensitiveParameter;

use function base64_encode;
use function explode;
use function file_get_contents;
use function http_build_query;
use function http_get_last_response_headers;
use function implode;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function microtime;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function stream_context_create;
use function var_export;

final class InfluxWriter implements MetricsWriterInterface
{
    private readonly string $writeUrl;

    public function __construct(
        string $baseUrl,
        #[SensitiveParameter]
        private readonly ?string $token = null,
        private readonly ?string $org = null,
        private readonly ?string $bucket = null,
        private readonly ?string $database = null,
        private readonly int $timeout = 2,
        private readonly bool $verifyPeer = true,
        private readonly ?string $username = null,
        #[SensitiveParameter]
        private readonly ?string $password = null,
    ) {
        $baseUrl = rtrim($baseUrl, '/');
        if ($timeout < 1 || !preg_match('~^https?://~i', $baseUrl) || preg_match('/[\\r\\n]/', $baseUrl . $token)) {
            throw new InvalidArgumentException('Invalid Influx URL, token or timeout.');
        }

        if ($database !== null && $database !== '') {
            $query          = http_build_query(['db' => $database, 'precision' => 'ns']);
            $this->writeUrl = $baseUrl . '/write?' . $query;

            return;
        }

        if ($org === null || $org === '' || $bucket === null || $bucket === '') {
            throw new InvalidArgumentException('Influx requires org and bucket for v2 API.');
        }

        $query          = http_build_query(['org' => $org, 'bucket' => $bucket, 'precision' => 'ns']);
        $this->writeUrl = $baseUrl . '/api/v2/write?' . $query;
    }

    public function write(Metric $metric): void
    {
        $line = $this->buildLine($metric);

        $headers = [
            'Content-Type: text/plain; charset=utf-8',
        ];

        if ($this->token !== null && $this->token !== '') {
            $headers[] = 'Authorization: Token ' . $this->token;
        } elseif ($this->username !== null) {
            $pass      = $this->password ?? '';
            $headers[] = 'Authorization: Basic ' . base64_encode($this->username . ':' . $pass);
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => implode("\r\n", $headers),
                'content'         => $line,
                'timeout'         => $this->timeout,
                'ignore_errors'   => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer'      => $this->verifyPeer,
                'verify_peer_name' => $this->verifyPeer,
            ],
        ]);

        $response = @file_get_contents($this->writeUrl, false, $context);
        if ($response === false) {
            throw new RuntimeException('Influx write failed.');
        }

        $statusCode = $this->extractStatusCode(http_get_last_response_headers() ?? []);
        if ($statusCode < 200 || $statusCode >= 300) {
            throw new RuntimeException(sprintf('Influx responded with status %d', $statusCode));
        }
    }

    /**
     * Формирует строку InfluxDB line protocol для метрики.
     *
     * Переводы строк (`\r`, `\n`) в имени метрики, ключах и значениях тегов, ключах полей заменяются пробелом
     * (который затем экранируется). Теги с пустым значением пропускаются.
     */
    public function buildLine(Metric $metric): string
    {
        $measurement = $this->escapeMeasurement($metric->name);

        $tagPairs = [];
        foreach ($metric->tags as $key => $value) {
            $value = (string) $value;
            if ($value === '') {
                continue;
            }

            $tagPairs[] = $this->escapeKey((string) $key) . '=' . $this->escapeKey($value);
        }

        $fieldPairs = [];
        foreach ($metric->fields as $key => $value) {
            $fieldPairs[] = $this->escapeKey((string) $key) . '=' . $this->formatFieldValue($value);
        }

        if ($fieldPairs === []) {
            throw new InvalidArgumentException('Influx metric requires at least one field.');
        }

        $tagsPart   = $tagPairs === [] ? '' : ',' . implode(',', $tagPairs);
        $fieldsPart = implode(',', $fieldPairs);
        $timestamp  = $metric->timestamp ?? $this->nanoTimestamp();

        return $measurement . $tagsPart . ' ' . $fieldsPart . ' ' . $timestamp;
    }

    private function nanoTimestamp(): int
    {
        $now     = microtime(true);
        $seconds = (int) $now;
        $nanos   = (int) (($now - $seconds) * 1000000000);

        return ($seconds * 1000000000) + $nanos;
    }

    private function stripNewlines(string $value): string
    {
        return str_replace(["\r\n", "\r", "\n"], ' ', $value);
    }

    /**
     * Экранирование имени измерения: обратный слэш, запятая, пробел.
     */
    private function escapeMeasurement(string $value): string
    {
        return str_replace(['\\', ',', ' '], ['\\\\', '\\,', '\\ '], $this->stripNewlines($value));
    }

    /**
     * Экранирование ключей и значений тегов, ключей полей: обратный слэш, запятая, знак равенства, пробел.
     */
    private function escapeKey(string $value): string
    {
        return str_replace(
            ['\\', ',', '=', ' '],
            ['\\\\', '\\,', '\\=', '\\ '],
            $this->stripNewlines($value),
        );
    }

    private function formatFieldValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return $value . 'i';
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('Influx field value must be a finite number.');
            }

            return var_export($value, true);
        }

        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $this->stripNewlines((string) $value));

        return '"' . $escaped . '"';
    }

    /**
     * @param list<string> $headers
     */
    private function extractStatusCode(array $headers): int
    {
        foreach ($headers as $header) {
            if (str_starts_with($header, 'HTTP/')) {
                $parts = explode(' ', $header);
                if (isset($parts[1]) && is_numeric($parts[1])) {
                    return (int) $parts[1];
                }
            }
        }

        return 0;
    }
}
