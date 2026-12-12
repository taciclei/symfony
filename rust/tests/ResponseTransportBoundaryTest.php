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
use Symfony\Component\HttpFoundation\Response;

final class ResponseTransportBoundaryTest extends TestCase
{
    public function testSendKeepsVirtualOrderAndOriginalArgumentCounts()
    {
        $response = new class extends Response {
            public array $calls = [];
            public array $frames = [];

            public function sendHeaders(?int $statusCode = null): static
            {
                $this->calls[] = ['headers', func_get_args()];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this;
            }

            public function sendContent(): static
            {
                $this->calls[] = ['content', func_get_args()];

                return $this;
            }

            public static function closeOutputBuffers(int $targetLevel, bool $flush): void
            {
                throw new LogicException('CLI must not close the buffers.');
            }
        };
        self::assertSame($response, $response->send(false));
        self::assertSame([['headers', []], ['content', []]], $response->calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_send', $response->frames, true));
        $response->calls = [];
        self::assertSame($response, $response->send());
        self::assertSame([['headers', []], ['content', []]], $response->calls);
    }

    public function testTemporaryHeaderResultStopsBeforeContentOnDestructorFailure()
    {
        $response = new class extends Response {
            public bool $temporary = false;
            public bool $contentSent = false;

            public function sendHeaders(?int $statusCode = null): static
            {
                $copy = clone $this;
                $copy->temporary = true;

                return $copy;
            }

            public function sendContent(): static
            {
                $this->contentSent = true;

                return $this;
            }

            public function __destruct()
            {
                if ($this->temporary) {
                    throw new RuntimeException('Header result failed.');
                }
            }
        };
        try {
            $response->send(false);
            self::fail('The temporary result must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Header result failed.', $error->getMessage());
        }
        self::assertFalse($response->contentSent);
    }

    public function testSendContentKeepsDirectPropertyReadAndBinaryOutput()
    {
        $response = new class extends Response {
            protected string $content {
                get => "body\xff\0";
            }

            public function getContent(): string|false
            {
                throw new LogicException('The getter must not be called.');
            }
        };
        ob_start();
        try {
            self::assertSame($response, $response->sendContent());
            self::assertSame("body\xff\0", ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    #[DataProvider('provideBuffers')]
    public function testBufferClosureKeepsCapabilitiesTargetAndCallback(bool $flush, int $flags, bool $closed)
    {
        $base = ob_get_level();
        $frames = [];
        ob_start();
        ob_start(static function (string $buffer) use (&$frames): string {
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

            return strtoupper($buffer);
        }, 0, $flags);
        echo 'payload';
        try {
            Response::closeOutputBuffers($base + 1, $flush);
            self::assertSame($base + ($closed ? 1 : 2), ob_get_level());
            self::assertSame($closed ? ($flush ? 'PAYLOAD' : '') : 'payload', ob_get_contents());
            if ($closed) {
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_response_close_buffers', $frames, true));
            }
        } finally {
            while (ob_get_level() > $base) {
                $status = ob_get_status();
                if ($status['flags'] & \PHP_OUTPUT_HANDLER_CLEANABLE) {
                    ob_end_clean();
                } else {
                    ob_end_flush();
                }
            }
        }
    }

    public static function provideBuffers(): array
    {
        return [
            [true, \PHP_OUTPUT_HANDLER_STDFLAGS, true], [false, \PHP_OUTPUT_HANDLER_STDFLAGS, true],
            [true, \PHP_OUTPUT_HANDLER_REMOVABLE | \PHP_OUTPUT_HANDLER_CLEANABLE, false],
            [false, \PHP_OUTPUT_HANDLER_REMOVABLE | \PHP_OUTPUT_HANDLER_FLUSHABLE, false],
        ];
    }

    public function testBufferCallbackExceptionPropagatesAfterEngineCleanup()
    {
        $base = ob_get_level();
        ob_start(static function (): string { throw new RuntimeException('Buffer failed.'); });
        echo 'pending';
        try {
            Response::closeOutputBuffers($base, false);
            self::fail('The output handler must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Buffer failed.', $error->getMessage());
            self::assertSame($base, ob_get_level());
        }
    }
}
