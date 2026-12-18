<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;

final class BodyReadTest extends TestCase
{
    public function testFormTakesPriorityWithoutMovingTheStream()
    {
        $stream = fopen('php://temp', 'r+');
        try {
            fwrite($stream, '{"id":7}');
            fseek($stream, 3);
            $request = new Request(request: ['id' => 42], content: $stream);
            $form = $request->getPayload();
            self::assertNotSame($request->request, $form);
            self::assertSame(42, $form->getInt('id'));
            $form->set('id', 23);
            self::assertSame(42, $request->request->getInt('id'));
            self::assertSame(3, ftell($stream));
            self::assertSame(['id' => 7], $request->toArray());
            self::assertTrue(feof($stream));
            $request->request->replace();
            self::assertSame(7, $request->getPayload()->getInt('id'));
            self::assertSame($stream, $request->getContent(true));
            self::assertSame(0, ftell($stream));
            self::assertFalse(feof($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testFilteredMemoryStreamIsReadThroughItsFilter()
    {
        $stream = fopen('php://memory', 'r+');
        try {
            fwrite($stream, '{"id":"abc"}');
            stream_filter_append($stream, 'string.toupper', \STREAM_FILTER_READ);
            $request = new Request(content: $stream);
            self::assertSame(['ID' => 'ABC'], $request->toArray());
            self::assertSame('{"ID":"ABC"}', $request->getContent());
            self::assertSame(['ID' => 'ABC'], $request->getPayload()->all());
        } finally {
            fclose($stream);
        }
    }

    public function testStringCreatesARewoundWritableTemporaryStream()
    {
        $request = new Request(content: "a\0\xff");
        $stream = $request->getContent(true);
        try {
            $meta = stream_get_meta_data($stream);
            self::assertSame('php://temp', $meta['uri']);
            self::assertSame('TEMP', $meta['stream_type']);
            self::assertSame('w+b', $meta['mode']);
            self::assertTrue($meta['seekable']);
            self::assertSame(0, ftell($stream));
            fwrite($stream, 'b');
            rewind($stream);
            self::assertSame("b\0\xff", stream_get_contents($stream));
            self::assertSame("a\0\xff", $request->getContent());
        } finally {
            fclose($stream);
        }
    }

    public function testContentReferenceStaysLiveAcrossDecodes()
    {
        $json = '{"value":1}';
        $request = new Request();
        Closure::bind(static function () use ($request, &$json) {
            $request->content = &$json;
        }, null, Request::class)();
        self::assertSame(['value' => 1], $request->toArray());
        $json = '{"value":2}';
        self::assertSame(2, $request->getPayload()->getInt('value'));
        $request->initialize(content: '[]');
        self::assertSame('[]', $json);
        self::assertSame([], $request->toArray());
    }

    public function testLazyRequestInitializesOnlyOnce()
    {
        $calls = 0;
        $request = (new ReflectionClass(Request::class))->newLazyGhost(static function (Request $request) use (&$calls) {
            ++$calls;
            $request->initialize(content: '{"id":3}');
        });
        self::assertSame(3, $request->getPayload()->getInt('id'));
        self::assertSame(['id' => 3], $request->toArray());
        self::assertSame(1, $calls);
    }

    public function testCompactRowsAreIndependentAndKeepDuplicateKeyOrder()
    {
        $row = '{"id":-3,"tag":"été","id":4,"row":[true,null,false,[],{},-0]}';
        $request = new Request(content: '['.implode(',', array_fill(0, 40, $row)).']');
        $expected = array_fill(0, 40, ['id' => 4, 'tag' => 'été', 'row' => [true, null, false, [], [], 0]]);
        $first = $request->toArray();
        self::assertSame($expected, $first);
        $first[0]['row'][0] = 123;
        self::assertTrue($first[1]['row'][0]);
        self::assertSame($expected, $request->getPayload()->all());
        self::assertSame($expected, $request->toArray());
    }

    #[DataProvider('provideJsonSuffixes')]
    public function testPartialCollectionsKeepTheJsonDecoderContract(string $suffix)
    {
        $text = '['.str_repeat('{"value":1},', 30).$suffix;
        $request = new Request(content: $text);
        json_decode("\xff");
        try {
            $expected = json_decode($text, true, 512, \JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            foreach (['toArray', 'getPayload'] as $method) {
                try {
                    $request->$method();
                    self::fail('Expected JSON failure.');
                } catch (JsonException $exception) {
                    self::assertSame('Could not decode request body.', $exception->getMessage());
                    self::assertSame($error->getCode(), $exception->getCode());
                    self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
                    self::assertSame($error->getMessage(), $exception->getPrevious()->getMessage());
                }
            }
        }

        if (isset($expected)) {
            self::assertSame($expected, $request->toArray());
            self::assertSame($expected, $request->getPayload()->all());
        }
        self::assertSame(\JSON_ERROR_UTF8, json_last_error());
        json_decode('null');
    }

    public static function provideJsonSuffixes(): iterable
    {
        yield 'integer boundaries' => ['['.\PHP_INT_MIN.','.\PHP_INT_MAX.']]'];
        yield 'big integer' => ['922337203685477580812345]'];
        yield 'numeric keys' => ['{"1":true,"-1":null,"01":"value"}]'];
        yield 'escapes' => ['{"\u0000":"\ud83d\ude03"}]'];
        yield 'floating point' => ['-0.125e2]'];
        yield 'whitespace' => [" { \"x\" : [] } \t]"];
        yield 'deeper list' => [str_repeat('[', 20).'0'.str_repeat(']', 21)];
        yield 'excess depth' => [str_repeat('[', 511).'0'.str_repeat(']', 512)];
        yield 'truncated' => ['{"x":'];
        yield 'extra bytes' => ['false]true'];
        yield 'trailing comma' => ['0,]'];
        yield 'leading zero' => ['-01]'];
        yield 'lone sign' => ['-]'];
        yield 'bad escape' => ['"\uD800"]'];
        yield 'control character' => ["\"a\0b\"]"];
        yield 'invalid bytes' => ["\"\xff\"]"];
    }

    #[DataProvider('provideScalars')]
    public function testJsonScalarTypeIsReportedWithoutChangingTheLastError(string $body, string $kind)
    {
        json_decode('{');
        $request = new Request(content: $body);
        foreach (['getPayload', 'toArray'] as $method) {
            try {
                $request->$method();
                self::fail('Expected a scalar error.');
            } catch (JsonException $e) {
                self::assertSame('JSON content was expected to decode to an array, "'.$kind.'" returned.', $e->getMessage());
                self::assertNull($e->getPrevious());
                self::assertSame(\JSON_ERROR_SYNTAX, json_last_error());
            }
        }
        json_decode('null');
    }

    public static function provideScalars(): iterable
    {
        yield ['null', 'null'];
        yield ['false', 'bool'];
        yield ['0', 'int'];
        yield ['-1.0', 'float'];
        yield ['"false"', 'string'];
    }

    public function testIntegerReadsUseLiveValuesAndKeepNumericKeys()
    {
        $value = 0;
        foreach ([InputBag::class, ParameterBag::class] as $class) {
            $bag = new $class([1 => &$value, '01' => '17', "a\0b" => '-1']);
            foreach (['+0', '-0', '42', '-9', ' 4 ', \PHP_INT_MIN, (string) \PHP_INT_MAX] as $number) {
                $value = $number;
                self::assertSame((int) $value, $bag->getInt('1', 42));
            }
            self::assertSame(17, $bag->getInt('01'));
            self::assertSame(-1, $bag->getInt("a\0b"));
            self::assertSame(-8, $bag->getInt('missing', -8));
        }
    }

    public function testInvalidIntegerReadsKeepTheirExceptionClasses()
    {
        foreach (['01', '9223372036854775808', '1e2', '1.0', "1\0", null] as $value) {
            foreach ([InputBag::class => BadRequestException::class, ParameterBag::class => Symfony\Component\HttpFoundation\Exception\UnexpectedValueException::class] as $class => $exception) {
                try {
                    (new $class(['id' => $value]))->getInt('id', 7);
                    self::fail('Expected conversion failure.');
                } catch (Throwable $e) {
                    self::assertSame($exception, $e::class);
                }
            }
        }
    }

    public function testNamespaceCallsBindSeparatelyOnFirstUse()
    {
        $script = <<<'PHP'
            namespace Symfony\Component\HttpFoundation;
            require $argv[1];

            $request = new Request(content: '{"id":"12"}');
            $input = new InputBag(['id' => '12']);
            $parameters = new ParameterBag(['id' => '12']);
            $output = [$request->toArray(), $input->getInt('id')];
            (new Request(content: ''))->getPayload();

            if ($request) {
                function json_decode($value, $assoc, $depth, $flags)
                {
                    return ['custom' => $value];
                }

                function filter_var($value, $filter, $options)
                {
                    return 17;
                }
            }

            $output[] = $request->toArray();
            $output[] = $request->getPayload()->all();
            $output[] = $input->getInt('id');
            $output[] = $parameters->getInt('id');
            $output[] = (new InputBag(['id' => ['12']]))->filter('id', null, \FILTER_VALIDATE_INT, \FILTER_REQUIRE_ARRAY);
            echo json_encode($output, \JSON_THROW_ON_ERROR);
            PHP;
        $command = [\PHP_BINARY, '-n'];
        if (extension_loaded('symfony_rust')) {
            $command = [...$command, '-d', 'extension='.getenv('SYMFONY_RUST_TEST_EXTENSION')];
        }
        $command = [...$command, '-r', $script, __DIR__.'/../test-runtime/vendor/autoload.php'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors.$output);
        self::assertSame('', $errors);
        self::assertSame([['id' => '12'], 12, ['id' => '12'], ['custom' => '{"id":"12"}'], 12, 17, [17]], json_decode($output, true, flags: \JSON_THROW_ON_ERROR));
    }
}
