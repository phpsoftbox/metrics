<?php

declare(strict_types=1);

namespace PhpSoftBox\Metrics\Tests;

use InvalidArgumentException;
use PhpSoftBox\Metrics\Adapter\InfluxWriter;
use PhpSoftBox\Metrics\Metric;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const INF;
use const NAN;

#[CoversClass(InfluxWriter::class)]
#[CoversMethod(InfluxWriter::class, 'buildLine')]
final class InfluxWriterTest extends TestCase
{
    /**
     * Проверим базовый формат строки: измерение, теги, поля и метку времени.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function buildsPlainLine(): void
    {
        $line = $this->writer()->buildLine(new Metric('errors_total', ['env' => 'prod'], ['value' => 1.5], 100));

        $this->assertSame('errors_total,env=prod value=1.5 100', $line);
    }

    /**
     * Проверим экранирование запятой и пробела в имени измерения; знак равенства в измерении не экранируется.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function escapesMeasurement(): void
    {
        $line = $this->writer()->buildLine(new Metric('my metric,x=1', [], ['value' => 1.0], 100));

        $this->assertSame('my\ metric\,x=1 value=1.0 100', $line);
    }

    /**
     * Проверим экранирование запятой, знака равенства, пробела и обратного слэша в ключах и значениях тегов.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function escapesTagKeysAndValues(): void
    {
        $metric = new Metric('m', ['a b,c=d' => 'x y,z=w\\'], ['value' => 1.0], 100);

        $line = $this->writer()->buildLine($metric);

        $this->assertSame('m,a\ b\,c\=d=x\ y\,z\=w\\\\ value=1.0 100', $line);
    }

    /**
     * Проверим, что перевод строки в значении тега не добавляет новую строку (метрику) в запрос.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function replacesNewlinesInTagValue(): void
    {
        $metric = new Metric('m', ['type' => "x\nevil,host=a value=999i 1\r\n"], ['value' => 1.0], 100);

        $line = $this->writer()->buildLine($metric);

        // Переводы строк заменены пробелами и экранированы: строка одна, инъекции нет.
        $this->assertStringNotContainsString("\n", $line);
        $this->assertStringNotContainsString("\r", $line);
        $this->assertSame('m,type=x\ evil\,host\=a\ value\=999i\ 1\  value=1.0 100', $line);
    }

    /**
     * Проверим, что переводы строк удаляются из имени измерения и ключа поля.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function replacesNewlinesInMeasurementAndFieldKey(): void
    {
        $line = $this->writer()->buildLine(new Metric("m\nx", [], ["f\rk" => 1.0], 100));

        $this->assertSame('m\ x f\ k=1.0 100', $line);
    }

    /**
     * Проверим, что обратный слэш на конце значения тега не экранирует следующий разделитель.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function trailingBackslashInTagDoesNotEscapeSeparator(): void
    {
        $line = $this->writer()->buildLine(new Metric('m', ['a' => 'x\\', 'b' => 'y'], ['value' => 1.0], 100));

        $this->assertSame('m,a=x\\\\,b=y value=1.0 100', $line);
    }

    /**
     * Проверим экранирование кавычки и обратного слэша в строковом поле.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function escapesStringFieldValue(): void
    {
        $line = $this->writer()->buildLine(new Metric('m', [], ['msg' => 'say "hi" \\'], 100));

        $this->assertSame('m msg="say \\"hi\\" \\\\" 100', $line);
    }

    /**
     * Проверим, что строка, похожая на число, всё равно передаётся как строковое поле в кавычках.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function numericStringFieldIsQuoted(): void
    {
        $line = $this->writer()->buildLine(new Metric('m', [], ['code' => '42'], 100));

        $this->assertSame('m code="42" 100', $line);
    }

    /**
     * Проверим форматирование типов полей: int с суффиксом i, float без суффикса, bool.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function formatsFieldTypes(): void
    {
        $metric = new Metric('m', [], ['i' => 3, 'f' => 2.0, 'g' => 0.1, 'b' => true, 'n' => false], 100);

        $line = $this->writer()->buildLine($metric);

        $this->assertSame('m i=3i,f=2.0,g=0.1,b=true,n=false 100', $line);
    }

    /**
     * Проверим, что теги с пустым значением пропускаются (Influx их не принимает).
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function skipsEmptyTagValues(): void
    {
        $line = $this->writer()->buildLine(new Metric('m', ['a' => '', 'b' => 'y'], ['value' => 1.0], 100));

        $this->assertSame('m,b=y value=1.0 100', $line);
    }

    /**
     * Проверим, что нечисловые float (INF/NAN) отклоняются.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function rejectsNonFiniteFloat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->writer()->buildLine(new Metric('m', [], ['value' => INF, 'x' => NAN], 100));
    }

    /**
     * Проверим, что метрика без полей отклоняется.
     *
     * @see InfluxWriter::buildLine()
     */
    #[Test]
    public function rejectsMetricWithoutFields(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->writer()->buildLine(new Metric('m', ['a' => 'b'], [], 100));
    }

    /** Перенос в строковом поле не создаёт вторую точку. @see InfluxWriter::buildLine() */
    #[Test]
    public function normalizesMultilineFields(): void
    {
        $line = $this->writer()->buildLine(new Metric('m', [], ['text' => "one\r\ntwo"], 100));
        self::assertSame('m text="one two" 100', $line);
    }

    private function writer(): InfluxWriter
    {
        return new InfluxWriter(baseUrl: 'http://influx:8086', database: 'metrics');
    }
}
