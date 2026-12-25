<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Configurator;

use PhpSoftBox\Metrics\MetricsClient;

interface MetricsFactoryInterface
{
    public function create(string $channel = 'app'): MetricsClient;
}
