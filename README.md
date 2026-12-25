# PHPSoftBox Metrics

Клиент для счётчиков, текущих значений и гистограмм на PHP 8.5+. Один вызов может отправить измерение в несколько хранилищ. Каналы, процессоры и обработчики устроены по тому же принципу, что в PHPSoftBox Logger. Пакеты можно использовать независимо.

## Установка

```sh
composer require phpsoftbox/metrics
```

Адаптер InfluxDB использует HTTP-потоки PHP и требует `allow_url_fopen=1`. Для Prometheus добавьте [PromPHP](https://github.com/PromPHP/prometheus_client_php).

```sh
composer require promphp/prometheus_client_php:^2.15.1
```

## Пример с Prometheus

```php
use PhpSoftBox\Metrics\Adapter\PrometheusWriter;
use PhpSoftBox\Metrics\MetricsClient;
use PhpSoftBox\Metrics\MetricType;
use PhpSoftBox\Metrics\PrometheusDefinition;
use Prometheus\Storage\InMemory;

$definitions = [
    'http_requests_total' => new PrometheusDefinition(
        MetricType::Counter,
        'HTTP requests',
        ['route' => ['index', 'checkout'], 'result' => ['ok', 'error']],
    ),
    'queue_size' => new PrometheusDefinition(MetricType::Gauge, 'Queued jobs'),
    'request_duration_seconds' => new PrometheusDefinition(
        MetricType::Histogram,
        'Request duration in seconds',
        ['route' => ['index', 'checkout']],
        [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5],
    ),
];

$prometheus = new PrometheusWriter(new InMemory(), $definitions);
$metrics = new MetricsClient($prometheus);
$metrics->increment('http_requests_total', 1, ['route' => 'index', 'result' => 'ok']);
$metrics->gauge('queue_size', 7);
$metrics->observe('request_duration_seconds', 0.12, ['route' => 'index']);

echo $prometheus->render();
```

| Метод | Prometheus | InfluxDB |
| --- | --- | --- |
| `increment()` | Прибавляет неотрицательное число к счётчику | Записывает величину приращения |
| `gauge()` | Устанавливает текущее значение | Записывает текущее значение |
| `observe()` | Обновляет интервалы гистограммы, сумму и количество | Записывает отдельное наблюдение |

Все операции принимают только конечные числа. Для поля `value` используется тип float. При передаче дополнительных полей в `increment()` имя `value` зарезервировано. Prometheus использует только это поле. Для разных операций задавайте разные имена измерений.

## PHP-FPM и Redis

`InMemory` подходит для примера в одном процессе. Для разных процессов и запросов подключите общее хранилище, например Redis с расширением `ext-redis`. В приложении и в обработчике сбора метрик используйте одинаковые определения и настройки.

```php
use PhpSoftBox\Metrics\Adapter\BestEffortWriter;
use PhpSoftBox\Metrics\Adapter\PrometheusWriter;
use PhpSoftBox\Metrics\MetricsClient;
use Prometheus\Storage\Redis;

Redis::setPrefix('store_metrics_v1:');
$storage = new Redis(['host' => 'redis', 'timeout' => 0.1, 'read_timeout' => 0.1]);
$prometheus = new PrometheusWriter($storage, $definitions);
$metrics = new MetricsClient(new BestEffortWriter($prometheus));
```

Пример ответа закрытого маршрута `GET /metrics` с уже созданным адаптером.

```php
try {
    $body = $prometheus->render();
    header('Content-Type: ' . $prometheus::CONTENT_TYPE);
    echo $body;
} catch (Throwable) {
    http_response_code(503);
}
```

- Ограничьте доступ к маршруту со стороны сборщика. Для каждого общего набора данных настройте одну цель сбора. В Grafana выберите Prometheus источником данных.
- Задайте конечные списки значений меток. Используйте имена маршрутов вместо URL. Не включайте токены, адреса, идентификаторы клиентов и тексты ошибок. Каждое сочетание значений создаёт отдельный ряд.
- Адаптер проверяет тип, состав и значения меток и приводит ключи к порядку определения. Пропущенная или неизвестная метка вызывает исключение. Для гистограмм задавайте возрастающие границы без `+Inf`, последний интервал добавляет PromPHP.
- Префикс Redis в PromPHP общий для процесса. Выделите приложению собственное хранилище или пространство ключей. При изменении схемы, границ или списка меток переходите на новую версию префикса одновременно у всех писателей и сборщика. После перехода удалите только устаревшие ключи своего приложения. Срок хранения в Prometheus не очищает Redis.

## Каналы и обработчики

```php
use PhpSoftBox\Metrics\Adapter\BestEffortWriter;
use PhpSoftBox\Metrics\Adapter\InfluxWriter;
use PhpSoftBox\Metrics\Configurator\MetricsFactory;

$influx = new InfluxWriter(
    baseUrl: 'https://influx.example.com',
    token: getenv('INFLUX_TOKEN') ?: null,
    org: 'acme',
    bucket: 'metrics',
    timeout: 1,
);

$factory = new MetricsFactory([
    'channels' => [
        'app' => [
            'handlers' => [new BestEffortWriter($prometheus)],
        ],
        'worker' => [
            'handlers' => [new BestEffortWriter($prometheus), new BestEffortWriter($influx)],
        ],
    ],
]);

$factory->create()->increment('http_requests_total', 1, ['route' => 'index', 'result' => 'ok']);
$factory->create('worker')->gauge('queue_size', 3);
```

Обработчик реализует `MetricsWriterInterface::write(Metric $metric)`. Для одного обработчика достаточно `new MetricsClient($writer)`. В конфигурации можно передать `writer` либо список `handlers`. Поддерживаются готовые объекты и описания `type` со значениями `null`, `influx`, `prometheus` (поля `storage` и `definitions`), `composite` (поле `writers`), `best_effort` (поле `writer`, необязательные `retry_seconds` и `on_failure`).

Фабрика выбирает конфигурацию по имени канала. Если секция `channels` задана, неизвестное имя вызывает ошибку. Метод `withChannel()` возвращает копию клиента с другим именем и теми же экземплярами обработчиков. Новое имя доступно в `Metric::$channel` и само по себе не создаёт метку или отдельный ряд.

### Процессоры

Каждый процессор реализует `PhpSoftBox\Metrics\Processor\ProcessorInterface`. Он получает неизменяемую запись и возвращает следующую. Пример добавляет метку канала. Разрешите её в определении соответствующей метрики Prometheus.

```php
use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\Processor\ProcessorInterface;

final class ChannelTag implements ProcessorInterface
{
    public function __invoke(Metric $metric): Metric
    {
        return $metric->withTags(['channel' => $metric->channel] + $metric->tags);
    }
}
```

Передайте экземпляры в `processors` или добавьте их через `pushProcessor()`. Вызов `pushHandler()` добавляет ещё один приёмник. Сначала клиент объединяет `default_tags` с метками вызова. Затем выполняет процессоры по порядку, применяет фильтр `allowed_tags` и передаёт одну запись всем обработчикам. Без фильтра допускаются все корректные ключи. Для непустого фильтра действует список конкретного измерения или запасной список `*`. Пустой список конкретной метрики убирает все её метки. Для дополнительных полей InfluxDB фильтр меток не применяется.

### Ошибки и доставка

По умолчанию исключение прерывает цепочку. Уже сделанные записи сохраняются. Чтобы продолжить после отказа отдельного приёмника, заверните его в `BestEffortWriter`. После ошибки он пропустит следующие записи на заданное число секунд в пределах экземпляра (по умолчанию 5). Для отчёта об ошибке передайте `onFailure` с аргументом `Throwable`. Этот режим подавляет также ошибки схемы при записи, поэтому проверяйте конфигурацию в строгом режиме. Сбой процессора происходит до вызова обработчиков.

Для группировки нескольких писателей доступен `CompositeWriter($writers, ignoreErrors: true)`. Он продолжает работу без паузы. Запись синхронная, без повторной доставки. InfluxDB выполняет один HTTP-запрос на точку, поэтому в чувствительных к задержке сценариях отправку лучше выносить в фон. Для InfluxDB 1.x используйте параметр `database` и при необходимости `username`, `password`. Для 2.x укажите `org`, `bucket` и `token`. Переводы строк в данных заменяются пробелами. Успешной считается запись с HTTP-статусом 2xx.

## Проверка

```sh
composer install
composer cs:check
composer test
```

Для интеграционного теста используйте изолированные Redis и InfluxDB 1.8 с базой `metrics`. Тест пишет синтетические данные. Без двух переменных окружения этот тест пропускается.

```sh
METRICS_TEST_REDIS_HOST=127.0.0.1 METRICS_TEST_INFLUX_URL=http://127.0.0.1:8086 vendor/bin/phpunit --fail-on-skipped
```
