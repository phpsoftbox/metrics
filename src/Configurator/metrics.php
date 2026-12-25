<?php

declare(strict_types=1);

use PhpSoftBox\Config\Config;
use PhpSoftBox\Metrics\Configurator\MetricsFactory;
use PhpSoftBox\Metrics\Configurator\MetricsFactoryInterface;
use PhpSoftBox\Metrics\MetricsClient;
use Psr\Container\ContainerInterface;

use function PhpSoftBox\Container\factory;

return [
    MetricsFactoryInterface::class => factory(static function (ContainerInterface $container): MetricsFactoryInterface {
        $config = [];
        if ($container->has(Config::class)) {
            $config = (array) $container->get(Config::class)->get('metrics', []);
        } elseif ($container->has('config')) {
            $config = (array) $container->get('config')->get('metrics', []);
        }

        return new MetricsFactory($config);
    }),
    MetricsClient::class => factory(static function (ContainerInterface $container): MetricsClient {
        return $container->get(MetricsFactoryInterface::class)->create();
    }),
];
