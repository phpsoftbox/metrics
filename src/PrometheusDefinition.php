<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics;

use InvalidArgumentException;

use function array_is_list;
use function count;
use function in_array;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function str_starts_with;
use function trim;

final readonly class PrometheusDefinition
{
    /**
     * @param array<string, non-empty-list<string>> $labels Конечное множество значений по каждому ключу.
     * @param ?non-empty-list<int|float> $buckets
     */
    public function __construct(
        public MetricType $type,
        public string $help,
        public array $labels = [],
        public ?array $buckets = null,
    ) {
        if (trim($help) === '' || !self::validText($help)) {
            throw new InvalidArgumentException('Expected single-line UTF-8 help.');
        }
        foreach ($labels as $key => $values) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $key)
                || str_starts_with($key, '__') || ($key === 'le' && $type === MetricType::Histogram)
                || !is_array($values) || !array_is_list($values) || $values === []) {
                throw new InvalidArgumentException('Invalid label definition.');
            }
            foreach ($values as $value) {
                if (!is_string($value) || $value === '' || !self::validText($value)) {
                    throw new InvalidArgumentException('Expected non-empty single-line UTF-8 label values.');
                }
            }
        }
        if ($buckets === null) {
            return;
        }
        if ($type !== MetricType::Histogram || $buckets === [] || !array_is_list($buckets)) {
            throw new InvalidArgumentException('Only histograms support a non-empty list of buckets.');
        }
        $previous = null;
        foreach ($buckets as $bound) {
            if ((!is_int($bound) && !is_float($bound)) || !is_finite($bound) || ($previous !== null && $previous >= $bound)) {
                throw new InvalidArgumentException('Bucket boundaries must be finite and strictly increasing.');
            }
            $previous = $bound;
        }
    }

    /** @return list<string> */
    public function labelValues(array $tags): array
    {
        if (count($tags) !== count($this->labels)) {
            throw new InvalidArgumentException('Unexpected label set.');
        }
        $result = [];
        foreach ($this->labels as $name => $values) {
            if (!in_array($tags[$name] ?? null, $values, true)) {
                throw new InvalidArgumentException('Missing or unsupported label value.');
            }
            $result[] = $tags[$name];
        }

        return $result;
    }

    private static function validText(string $value): bool
    {
        return preg_match('/^[^\x00-\x1f\x7f]*$/uD', $value) === 1;
    }
}
