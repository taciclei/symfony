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
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;

final class BinaryFileSendBoundaryTest extends TestCase
{
    private int $abort;

    protected function setUp(): void
    {
        $this->abort = ignore_user_abort();
    }

    protected function tearDown(): void
    {
        ignore_user_abort($this->abort);
    }

    public function testRegularFileSendsBinaryDataRepeatedlyAndLeavesAbortEnabled()
    {
        $path = tempnam(sys_get_temp_dir(), 'sf-binary-');
        file_put_contents($path, "a\0\xff0b");
        try {
            $response = new BinaryFileResponse($path, 200, [], false, null, false, false);
            $response->setChunkSize(1);
            ob_start();
            try {
                $response->sendContent();
                $response->sendContent();
                self::assertSame("a\0\xff0ba\0\xff0b", ob_get_contents());
            } finally {
                ob_end_clean();
            }
            self::assertSame(1, ignore_user_abort());
        } finally {
            unlink($path);
        }
    }

    public function testTemporaryStreamRewindsBeforeOffsetAndKeepsItsLifetime()
    {
        $temporary = new SplTempFileObject();
        $temporary->fwrite("a\0\xff0b");
        $response = new class($temporary, 200, [], false, null, false, false) extends BinaryFileResponse {
            public function select(): void
            {
                $this->offset = 1;
                $this->maxlen = 3;
            }
        };
        $response->select();
        $response->deleteFileAfterSend()->setChunkSize(2);
        ob_start();
        try {
            $response->sendContent();
            $response->sendContent();
            self::assertSame("\0\xff0\0\xff0", ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame(4, $temporary->ftell());
        self::assertSame(5, $temporary->fstat()['size']);
    }

    #[DataProvider('provideSuppressed')]
    public function testDeletionStillRunsWhenContentIsSuppressed(string $mode)
    {
        $path = tempnam(sys_get_temp_dir(), 'sf-binary-');
        file_put_contents($path, 'content');
        try {
            $response = new BinaryFileResponse($path, 'failed' === $mode ? 404 : 200, [], false, null, false, false);
            $response->deleteFileAfterSend();
            if ('head' === $mode) {
                $response->prepare(Request::create('/', 'HEAD'));
            }
            ignore_user_abort(false);
            ob_start();
            try {
                self::assertSame($response, $response->sendContent());
                self::assertSame('', ob_get_contents());
            } finally {
                ob_end_clean();
            }
            self::assertFileDoesNotExist($path);
            self::assertSame(0, ignore_user_abort());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public static function provideSuppressed(): array
    {
        return [['failed'], ['head']];
    }

    public function testFalseReadStopsWhileZeroStringIsWrittenAndNativeLoopRuns()
    {
        $temporary = new class extends SplTempFileObject {
            public array $calls = [];
            private int $position = 0;

            public function rewind(): void
            {
                $this->calls[] = 'rewind';
            }

            public function eof(): bool
            {
                $this->calls[] = 'eof';

                return false;
            }

            public function fread(int $length): string|false
            {
                $this->calls[] = ['read', $length, in_array('symfony_rust_http_binary_send', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return 0 === $this->position++ ? '0' : false;
            }
        };
        $response = new BinaryFileResponse($temporary, 200, [], false, null, false, false);
        $response->setChunkSize(2);
        ob_start();
        try {
            $response->sendContent();
            self::assertSame('0', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame(['rewind', 'eof', ['read', 2, extension_loaded('symfony_rust')], 'eof', ['read', 2, extension_loaded('symfony_rust')]], $temporary->calls);
    }

    public function testChunkSizeIsRereadAfterSelectionAndMaximumIsCapturedAfterOpening()
    {
        $temporary = new SplTempFileObject();
        $temporary->fwrite('abcdef');
        $response = new class($temporary, 200, [], false, null, false, false) extends BinaryFileResponse {
            public int $chunks = 0;
            public int $lengths = 0;
            protected int $chunkSize = 2 { get { return 0 === $this->chunks++ % 2 ? 2 : 1; } }
            protected int $maxlen = -1 { get { return 0 === $this->lengths++ ? 5 : 3; } }
        };
        ob_start();
        try {
            $response->sendContent();
            self::assertSame('abc', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame(2, $response->lengths);
        self::assertSame(3, $response->chunks);
    }

    public function testReadExceptionKeepsPartialOutputAndDoesNotCloseTemporaryObject()
    {
        $temporary = new class extends SplTempFileObject {
            private int $reads = 0;

            public function rewind(): void
            {
            }

            public function eof(): bool
            {
                return false;
            }

            public function fread(int $length): string|false
            {
                if (0 === $this->reads++) {
                    return 'prefix';
                }
                throw new RuntimeException('Read failed.');
            }
        };
        $response = new BinaryFileResponse($temporary, 200, [], false, null, false, false);
        $response->deleteFileAfterSend();
        ob_start();
        try {
            try {
                $response->sendContent();
                self::fail('Reading must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Read failed.', $error->getMessage());
            }
            self::assertSame('prefix', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $temporary->fstat()['size']);
    }
}
