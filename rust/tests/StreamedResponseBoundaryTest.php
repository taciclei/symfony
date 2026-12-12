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
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StreamedResponseBoundaryTest extends TestCase
{
    #[DataProvider('provideInitializers')]
    public function testConstructorKeepsCallablePrecedenceAndFalseyChunks(string $kind, ?string $method)
    {
        $value = match ($kind) {
            'null' => null,
            'empty' => [],
            'array' => ['value'],
            'iterator' => new ArrayIterator([]),
            'both' => new class implements IteratorAggregate {
                public function __invoke(): void
                {
                }

                public function getIterator(): Traversable
                {
                    throw new LogicException('Construction must not iterate.');
                }
            },
        };
        $response = new class($value) extends StreamedResponse {
            public array $calls = [];
            public array $frames = [];

            public function setCallback(callable $callback): static
            {
                $this->calls[] = ['callback', func_num_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this;
            }

            public function setChunks(iterable $chunks): static
            {
                $this->calls[] = ['chunks', func_num_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this;
            }

            public function streamed(): bool
            {
                return $this->streamed;
            }
        };
        self::assertSame(null === $method ? [] : [[$method, 1]], $response->calls);
        self::assertFalse($response->streamed());
        if (null !== $method) {
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_stream_initialize', $response->frames, true));
        }
    }

    public static function provideInitializers(): array
    {
        return [['null', null], ['empty', null], ['array', 'chunks'], ['iterator', 'chunks'], ['both', 'callback']];
    }

    public function testMissingCallbackMarksResponseBeforeFailureAndDoesNotRetry()
    {
        $response = new StreamedResponse();
        try {
            $response->sendContent();
            self::fail('The missing callback must fail.');
        } catch (LogicException $error) {
            self::assertSame('The Response callback must be set.', $error->getMessage());
        }
        $calls = 0;
        $response->setCallback(static function () use (&$calls): void { ++$calls; });
        self::assertSame($response, $response->sendContent());
        self::assertSame(0, $calls);
        ($response->getCallback())();
        self::assertSame(1, $calls);
    }

    public function testRecursiveAndFailingCallbackRunsOnlyOnce()
    {
        $response = new StreamedResponse();
        $failure = new RuntimeException('Stream failed.');
        $calls = 0;
        $frames = [];
        $response->setCallback(static function () use ($response, $failure, &$calls, &$frames): void {
            ++$calls;
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
            $response->sendContent();
            throw $failure;
        });
        try {
            $response->sendContent();
            self::fail('The callback must fail.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame($response, $response->sendContent());
        self::assertSame(1, $calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_stream_content', $frames, true));
    }

    public function testCallbackHookIsReadAgainAfterIsset()
    {
        $response = new class extends StreamedResponse {
            public int $reads = 0;
            public int $calls = 0;
            protected ?Closure $callback = null {
                get {
                    ++$this->reads;
                    if (1 === $this->reads) {
                        return static function (): void { throw new LogicException('The first closure must not run.'); };
                    }

                    return function (): void { ++$this->calls; };
                }
            }
        };
        self::assertSame($response, $response->sendContent());
        self::assertSame([2, 1], [$response->reads, $response->calls]);
    }

    #[DataProvider('provideContent')]
    public function testContentValidationKeepsStateBeforeAndAfterFailure(?string $content)
    {
        $response = new class extends StreamedResponse {
            public array $frames = [];
            protected bool $streamed = false {
                set {
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                    $this->streamed = $value;
                }
            }

            public function streamed(): bool
            {
                return $this->streamed;
            }
        };
        try {
            $response->setContent($content);
            self::assertNull($content);
        } catch (LogicException $error) {
            self::assertNotNull($content);
            self::assertSame('The content cannot be set on a StreamedResponse instance.', $error->getMessage());
        }
        self::assertSame(null === $content, $response->streamed());
        if (null === $content) {
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_stream_set_content', $response->frames, true));
        }
    }

    public static function provideContent(): array
    {
        return [[null], [''], ['0'], ["body\xff\0"]];
    }

    public function testChunkCallbackKeepsCapturedValuesAcrossRepeatedInvocation()
    {
        $later = 'second';
        $first = new class($later) implements Stringable {
            public function __construct(private string &$later)
            {
            }

            public function __toString(): string
            {
                $this->later = 'changed';

                return "first\xff\0";
            }
        };
        $response = new StreamedResponse([$first, &$later, 0, false]);
        $callback = $response->getCallback();
        $chunks = [];
        $frames = [];
        ob_start(static function (string $buffer, int $phase) use (&$chunks, &$frames): string {
            if ($phase & \PHP_OUTPUT_HANDLER_FLUSH) {
                $chunks[] = $buffer;
                $frames = array_merge($frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
            }

            return '';
        });
        try {
            $callback();
            $callback();
        } finally {
            ob_end_clean();
        }
        self::assertSame(["first\xff\0", 'changed', '0', '', "first\xff\0", 'changed', '0', ''], $chunks);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_stream_chunks', $frames, true));
    }

    public function testChunkIterationDoesNotReadUnusedKeys()
    {
        $iterator = new class implements Iterator {
            private int $position = 0;

            public function rewind(): void
            {
                $this->position = 0;
            }

            public function valid(): bool
            {
                return $this->position < 2;
            }

            public function current(): mixed
            {
                return (string) $this->position;
            }

            public function key(): mixed
            {
                throw new LogicException('Chunk keys must not be read.');
            }

            public function next(): void
            {
                ++$this->position;
            }
        };
        $response = new StreamedResponse($iterator);
        $chunks = [];
        ob_start(static function (string $buffer, int $phase) use (&$chunks): string {
            if ($phase & \PHP_OUTPUT_HANDLER_FLUSH) {
                $chunks[] = $buffer;
            }

            return '';
        });
        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
        }
        self::assertSame(['0', '1'], $chunks);
    }

    public function testProtectedCallableKeepsParentScope()
    {
        $response = new class extends StreamedResponse {
            public function __construct()
            {
                parent::__construct([$this, 'output']);
            }

            protected function output(): void
            {
                echo 'protected';
            }
        };
        ob_start();
        try {
            $response->sendContent();
            self::assertSame('protected', ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }
}
