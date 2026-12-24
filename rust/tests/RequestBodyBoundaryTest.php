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
use Symfony\Component\HttpFoundation\Exception\JsonException as RequestJsonException;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class RequestBodyBoundaryTest extends TestCase
{
    public function testContentKeepsRepeatedPropertyReadsAndNativeSelection()
    {
        $request = new class([], [], [], [], [], [], 'body') extends Request {
            public array $frames = [];
            public int $reads = 0;
            protected $content {
                get {
                    ++$this->reads;
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                    return $this->content;
                }
            }
        };
        self::assertSame('body', $request->getContent());
        self::assertSame(4, $request->reads);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_content', $request->frames, true));
    }

    public function testLiveStreamIdentityAndPositionArePreserved()
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "body\0\xff");
        $request = new Request([], [], [], [], [], [], $stream);
        try {
            self::assertSame($stream, $request->getContent(true));
            self::assertSame(0, ftell($stream));
            self::assertSame('bo', fread($stream, 2));
            self::assertSame("body\0\xff", $request->getContent());
            self::assertSame(6, ftell($stream));
            self::assertSame($stream, $request->getContent(true));
            self::assertSame(0, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testStringContentCreatesIndependentStreams()
    {
        $request = new Request([], [], [], [], [], [], "a\0b");
        $first = $request->getContent(true);
        $second = $request->getContent(true);
        try {
            self::assertNotSame($first, $second);
            self::assertSame("a\0b", stream_get_contents($first));
            self::assertSame("a\0b", stream_get_contents($second));
            self::assertSame("a\0b", $request->getContent());
        } finally {
            fclose($first);
            fclose($second);
        }
    }

    public function testClosedStreamIsNotTreatedAsALiveResource()
    {
        $stream = fopen('php://memory', 'r+');
        fclose($stream);
        $request = new Request([], [], [], [], [], [], $stream);
        self::assertSame($stream, $request->getContent());
        $fresh = $request->getContent(true);
        try {
            self::assertIsResource($fresh);
            self::assertSame('', stream_get_contents($fresh));
        } finally {
            fclose($fresh);
        }
    }

    public function testContentIsReadAgainAfterTheResourceProbe()
    {
        $stream = fopen('php://memory', 'r+');
        $request = new class($stream) extends Request {
            private int $reads = 0;
            protected $content {
                get => 1 === ++$this->reads ? $this->content : 'changed';
            }

            public function __construct($stream)
            {
                parent::__construct([], [], [], [], [], [], $stream);
            }
        };
        try {
            $request->getContent(true);
            self::fail('The changed property must reach rewind.');
        } catch (TypeError $error) {
            self::assertStringContainsString('rewind(): Argument #1 ($stream) must be of type resource, string given', $error->getMessage());
        } finally {
            fclose($stream);
        }
    }

    public function testPayloadClonesTheBagSelectedAfterCount()
    {
        $request = new class([], ['original' => 'value']) extends Request {
            public InputBag $replacement;
            public array $frames = [];
            private int $reads = 0;
            public InputBag $request {
                get {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                    return 1 === ++$this->reads ? $this->request : $this->replacement;
                }
            }

            public function getContent(bool $asResource = false)
            {
                throw new LogicException('Form payload must skip body reading.');
            }
        };
        $request->replacement = new InputBag(['replacement' => 'value']);
        $payload = $request->getPayload();
        self::assertSame(['replacement' => 'value'], $payload->all());
        self::assertNotSame($request->replacement, $payload);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_payload', $request->frames, true));
    }

    #[DataProvider('providePayloadMethods')]
    public function testJsonDecodingKeepsVirtualCallsAndBigIntegers(string $method)
    {
        $request = new class extends Request {
            public array $frames = [];
            public array $arguments = [];
            public string $body = '{"large":9223372036854775808,"nested":[true,null]}';

            public function &getContent(bool $asResource = false)
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                $this->arguments[] = func_get_args();

                return $this->body;
            }
        };
        $result = $request->$method();
        self::assertSame(['large' => '9223372036854775808', 'nested' => [true, null]], $result instanceof InputBag ? $result->all() : $result);
        self::assertSame([[]], $request->arguments);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_payload', $request->frames, true));
        self::assertSame('{"large":9223372036854775808,"nested":[true,null]}', $request->body);
    }

    public static function providePayloadMethods(): array
    {
        return [['toArray'], ['getPayload']];
    }

    #[DataProvider('providePayloadMethods')]
    public function testContentGetterExceptionsAreNotWrapped(string $method)
    {
        $error = new JsonException('Getter failed.');
        $request = new class($error) extends Request {
            public function __construct(private Throwable $error)
            {
                parent::__construct();
            }

            public function getContent(bool $asResource = false)
            {
                throw $this->error;
            }
        };
        try {
            $request->$method();
            self::fail('Getter must fail.');
        } catch (JsonException $actual) {
            self::assertSame($error, $actual);
            self::assertNull($actual->getPrevious());
        }
    }

    #[DataProvider('providePayloadMethods')]
    public function testDestructorFailureKeepsTheDecodeExceptionChain(string $method)
    {
        $error = new LogicException('Invalid content released.');
        $request = new class($error) extends Request {
            public function __construct(private Throwable $error)
            {
                parent::__construct();
            }

            public function getContent(bool $asResource = false)
            {
                return new class($this->error) implements Stringable {
                    public function __construct(private Throwable $error)
                    {
                    }

                    public function __toString(): string
                    {
                        return '{';
                    }

                    public function __destruct()
                    {
                        throw $this->error;
                    }
                };
            }
        };
        try {
            $request->$method();
            self::fail('Destructor must fail.');
        } catch (LogicException $actual) {
            self::assertSame($error, $actual);
            self::assertInstanceOf(RequestJsonException::class, $actual->getPrevious());
            self::assertInstanceOf(JsonException::class, $actual->getPrevious()->getPrevious());
            self::assertSame(\JSON_ERROR_SYNTAX, $actual->getPrevious()->getPrevious()->getCode());
        }
    }

    #[DataProvider('provideJsonFailures')]
    public function testJsonErrorsKeepClassMessageAndPrevious(string $body, string $message, int $code, ?string $previous)
    {
        foreach (['toArray', 'getPayload'] as $method) {
            $request = new Request([], [], [], [], [], [], $body);
            try {
                $request->$method();
                self::fail('Invalid JSON must fail.');
            } catch (RequestJsonException $error) {
                self::assertSame($message, $error->getMessage());
                self::assertSame($code, $error->getCode());
                self::assertSame($previous, $error->getPrevious()?->getMessage());
                if (null !== $previous) {
                    self::assertInstanceOf(JsonException::class, $error->getPrevious());
                }
            }
        }
    }

    public static function provideJsonFailures(): array
    {
        return [
            ['{', 'Could not decode request body.', \JSON_ERROR_SYNTAX, 'Syntax error'],
            ["\xff", 'Could not decode request body.', \JSON_ERROR_UTF8, 'Malformed UTF-8 characters, possibly incorrectly encoded'],
            ['null', 'JSON content was expected to decode to an array, "null" returned.', 0, null],
            ['false', 'JSON content was expected to decode to an array, "bool" returned.', 0, null],
            ['1', 'JSON content was expected to decode to an array, "int" returned.', 0, null],
            ['1.5', 'JSON content was expected to decode to an array, "float" returned.', 0, null],
            ['"text"', 'JSON content was expected to decode to an array, "string" returned.', 0, null],
        ];
    }

    public function testEmptyBodyPolicyDiffersBetweenPayloadAndArray()
    {
        $request = new Request([], [], [], [], [], [], '');
        self::assertSame([], $request->getPayload()->all());
        $this->expectException(RequestJsonException::class);
        $this->expectExceptionMessage('Request body is empty.');
        $request->toArray();
    }

    #[DataProvider('providePayloadMethods')]
    public function testJsonAssignmentReleasesStringableInsideTheCatchScope(string $method)
    {
        $error = new JsonException('Decoded content released.', 17);
        $request = new class($error) extends Request {
            public function __construct(private Throwable $error)
            {
                parent::__construct();
            }

            public function getContent(bool $asResource = false)
            {
                return new class($this->error) implements Stringable {
                    public function __construct(private Throwable $error)
                    {
                    }

                    public function __toString(): string
                    {
                        return '{}';
                    }

                    public function __destruct()
                    {
                        throw $this->error;
                    }
                };
            }
        };
        try {
            $request->$method();
            self::fail('Stringable release must fail.');
        } catch (RequestJsonException $actual) {
            self::assertSame('Could not decode request body.', $actual->getMessage());
            self::assertSame(17, $actual->getCode());
            self::assertSame($error, $actual->getPrevious());
            self::assertNull($error->getPrevious());
        }
    }
}
