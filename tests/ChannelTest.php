<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Tests;

use InvalidArgumentException;
use PhpSoftBox\Metrics\Adapter\BestEffortWriter;
use PhpSoftBox\Metrics\Adapter\CompositeWriter;
use PhpSoftBox\Metrics\Configurator\MetricsFactory;
use PhpSoftBox\Metrics\Metric;
use PhpSoftBox\Metrics\MetricsClient;
use PhpSoftBox\Metrics\MetricsWriterInterface;
use PhpSoftBox\Metrics\Processor\ProcessorInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(MetricsFactory::class)]
#[CoversClass(MetricsClient::class)]
#[CoversClass(CompositeWriter::class)]
#[CoversClass(BestEffortWriter::class)]
#[CoversMethod(MetricsFactory::class, 'create')]
#[CoversMethod(MetricsClient::class, 'increment')]
#[CoversMethod(CompositeWriter::class, 'write')]
#[CoversMethod(BestEffortWriter::class, 'write')]
final class ChannelTest extends TestCase
{
    /** Процессоры вызываются по порядку один раз, обработчики получают одну отфильтрованную запись. @see MetricsFactory::create() */
    #[Test]
    public function processesOnceBeforeFanOut(): void
    {
        $first = $this->createMock(ProcessorInterface::class);
        $first->expects(self::once())->method('__invoke')->willReturnCallback(
            static fn (Metric $metric) => $metric->withTags(['phase' => 'start', 'unsafe' => 'redacted']),
        );
        $second = $this->createMock(ProcessorInterface::class);
        $second->expects(self::once())->method('__invoke')->willReturnCallback(static function (Metric $metric) {
            self::assertSame('start', $metric->tags['phase']);

            return $metric->withTags(['phase' => 'end'] + $metric->tags);
        });
        $received  = [];
        $collector = static function (Metric $metric) use (&$received): void {
            $received[] = $metric;
        };
        $left  = $this->createMock(MetricsWriterInterface::class);
        $right = $this->createMock(MetricsWriterInterface::class);
        foreach ([$left, $right] as $target) {
            $target->expects(self::once())->method('write')->willReturnCallback($collector);
        }

        $factory = new MetricsFactory(['channels' => [
            'app' => ['handlers' => ['null']],
            'ops' => ['processors' => [$first, $second], 'handlers' => [$left, $right], 'allowed_tags' => ['*' => ['phase']]],
        ]]);

        $factory->create()->increment('skipped_total');
        $factory->create('ops')->increment('requests_total');
        self::assertSame($received[0], $received[1]);
        self::assertSame('ops', $received[0]->channel);
        self::assertSame(['phase' => 'end'], $received[0]->tags);
    }

    /** Добавление обработчика в копию оставляет исходный канал без изменений. @see MetricsClient::withChannel() */
    #[Test]
    public function clonesThePipeline(): void
    {
        $client = new MetricsClient();

        $other  = $client->withChannel('worker');
        $target = $this->createMock(MetricsWriterInterface::class);
        $target->expects(self::once())->method('write')->with(self::callback(static fn (Metric $metric) => $metric->channel === 'worker'));
        $other->pushHandler($target);
        $other->gauge('pending', 42);
        $client->gauge('pending', 0);
        self::assertSame('app', $client->getName());
    }

    /** Пустой список меток конкретной метрики перекрывает общий. @see MetricsClient::increment() */
    #[Test]
    public function explicitEmptyListDropsEveryTag(): void
    {
        $writer = $this->createMock(MetricsWriterInterface::class);
        $writer->expects(self::once())->method('write')->with(self::callback(static fn (Metric $metric) => $metric->tags === []));
        new MetricsClient($writer, ['*' => ['env'], 'events_total' => []], ['env' => 'test'])->increment('events_total', 1, ['id' => 42]);
    }

    /** Поля не могут заменить значение счётчика. @see MetricsClient::increment() */
    #[Test]
    public function preventsValueOverride(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MetricsClient()->increment('events_total', 1, [], ['value' => -5]);
    }

    /** Неизвестный канал не переадресует данные другому получателю. @see MetricsFactory::create() */
    #[Test]
    public function rejectsUnknownChannel(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MetricsFactory(['channels' => ['app' => []]])->create('missing');
    }

    /** При аварии одного хранилища следующее получает обе записи, повтор сбоя откладывается. @see BestEffortWriter::write() */
    #[Test]
    public function isolatesOneFailedHandler(): void
    {
        $fault = $this->createMock(MetricsWriterInterface::class);
        $fault->expects(self::once())->method('write')->willThrowException(new RuntimeException());
        $next = $this->createMock(MetricsWriterInterface::class);
        $next->expects(self::exactly(2))->method('write');
        $client = new MetricsFactory(['handlers' => [
            ['type' => 'best_effort', 'writer' => $fault, 'retry_seconds' => 60, 'on_failure' => static fn () => throw new RuntimeException()],
            $next,
        ]])->create();
        $client->increment('events_total');
        $client->increment('events_total');
    }

    /** Составная запись по умолчанию сохраняет исходное исключение. @see CompositeWriter::write() */
    #[Test]
    public function propagatesOriginalFailure(): void
    {
        $writer = $this->createStub(MetricsWriterInterface::class);
        $writer->method('write')->willThrowException(new RuntimeException('failed'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('failed');
        new MetricsClient(new CompositeWriter([$writer]))->increment('events_total');
    }

    /** В режиме игнорирования сбоев сохраняется запись во второй приёмник. @see CompositeWriter::write() */
    #[Test]
    public function continuesOnIgnoredFailure(): void
    {
        $writer = $this->createStub(MetricsWriterInterface::class);
        $writer->method('write')->willThrowException(new RuntimeException());
        $next = $this->createMock(MetricsWriterInterface::class);
        $next->expects(self::once())->method('write');
        new MetricsClient(new CompositeWriter([$writer, $next], true))->increment('events_total');
    }
}
