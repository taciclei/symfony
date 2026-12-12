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
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

final class BinaryFileInitializationBoundaryTest extends TestCase
{
    public function testConstructorUsesVirtualSettersInOrderAndNativePolicy()
    {
        $calls = [];
        $response = new class(__FILE__, $calls) extends BinaryFileResponse {
            public function __construct(string $path, public array &$calls)
            {
                parent::__construct($path, 201, [], true, 'attachment', true, true);
            }

            public function setFile(SplFileInfo|string $file, ?string $disposition = null, bool $etag = false, bool $modified = true): static
            {
                $this->calls[] = ['file', $disposition, $etag, $modified, in_array('symfony_rust_http_binary_initialize', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return parent::setFile($file, $disposition, $etag, $modified);
            }

            public function setAutoEtag(): static
            {
                $this->calls[] = ['etag'];

                return $this;
            }

            public function setAutoLastModified(): static
            {
                $this->calls[] = ['modified'];

                return $this;
            }

            public function setContentDisposition(string $disposition, string $filename = '', string $fallback = ''): static
            {
                $this->calls[] = ['disposition', $disposition];

                return $this;
            }

            public function setPublic(): static
            {
                $this->calls[] = ['public'];

                return $this;
            }
        };
        self::assertSame([['file', 'attachment', true, true, extension_loaded('symfony_rust')], ['etag'], ['modified'], ['disposition', 'attachment'], ['public']], $calls);
        self::assertSame(201, $response->getStatusCode());
    }

    public function testTemporaryStateIsPublishedBeforeFailedReplacement()
    {
        $temporary = new SplTempFileObject();
        $response = new class($temporary) extends BinaryFileResponse {
            public function temporary(): ?SplTempFileObject
            {
                return $this->tempFileObject;
            }
        };
        $file = $response->getFile();
        self::assertSame($temporary, $response->temporary());
        try {
            $response->setFile(__DIR__.'/missing-binary-file');
            self::fail('A missing file must fail.');
        } catch (FileNotFoundException) {
            self::assertNull($response->temporary());
        }
        self::assertSame($file, $response->getFile());
    }

    public function testUnreadableFileKeepsPreviousFileAndCallsNoOptionalSetter()
    {
        $response = new class(__FILE__) extends BinaryFileResponse {
            public array $calls = [];

            public function setAutoEtag(): static
            {
                $this->calls[] = 'etag';

                return $this;
            }

            public function setAutoLastModified(): static
            {
                $this->calls[] = 'modified';

                return $this;
            }
        };
        $response->calls = [];
        $old = $response->getFile();
        $file = new class(__FILE__) extends File {
            public function isReadable(): bool
            {
                return false;
            }
        };
        try {
            $response->setFile($file, 'attachment', true, true);
            self::fail('An unreadable file must fail.');
        } catch (FileException $error) {
            self::assertSame('File must be readable.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_binary_file', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame($old, $response->getFile());
        self::assertSame([], $response->calls);
    }

    public function testTemporaryFilesSkipAutomaticDateButKeepOptionalSetterOrder()
    {
        $response = new class(__FILE__) extends BinaryFileResponse {
            public array $calls = [];

            public function setAutoEtag(): static
            {
                $this->calls[] = 'etag';

                return $this;
            }

            public function setAutoLastModified(): static
            {
                $this->calls[] = 'modified';

                return $this;
            }

            public function setContentDisposition(string $disposition, string $filename = '', string $fallback = ''): static
            {
                $this->calls[] = $disposition;

                return $this;
            }
        };
        $response->calls = [];
        self::assertSame($response, $response->setFile(new SplTempFileObject(), 'attachment', true, true));
        self::assertSame(['etag', 'attachment'], $response->calls);
        $response->calls = [];
        $response->setFile(new SplFileInfo(__FILE__), '0', false, false);
        self::assertSame([], $response->calls);
    }

    #[DataProvider('provideChunkSizes')]
    public function testChunkValidationKeepsPriorState(int $size, bool $valid)
    {
        $response = new class(__FILE__) extends BinaryFileResponse {
            public function size(): int
            {
                return $this->chunkSize;
            }
        };
        $response->setChunkSize(5);
        try {
            self::assertSame($response, $response->setChunkSize($size));
            self::assertTrue($valid);
        } catch (InvalidArgumentException $error) {
            self::assertFalse($valid);
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_binary_chunk', array_column($error->getTrace(), 'function'), true));
        }
        self::assertSame($valid ? $size : 5, $response->size());
    }

    public static function provideChunkSizes(): array
    {
        return [[0, false], [-1, false], [1, true], [\PHP_INT_MAX, true]];
    }

    #[DataProvider('provideNames')]
    public function testDispositionFallbackPreservesEncodingAndBinaryCharacters(string $filename, string $fallback, string $expected)
    {
        $response = new BinaryFileResponse(__FILE__);
        $response->headers = $headers = new class extends ResponseHeaderBag {
            public array $arguments = [];
            public array $frames = [];

            public function makeDisposition(string $disposition, string $filename, string $filenameFallback = ''): string
            {
                $this->arguments = [$disposition, $filename, $filenameFallback];
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return 'recorded';
            }
        };
        self::assertSame($response, $response->setContentDisposition('attachment', $filename, $fallback));
        self::assertSame(['attachment', $filename, $expected], $headers->arguments);
        self::assertSame('recorded', $headers->get('Content-Disposition'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_binary_disposition', $headers->frames, true));
    }

    public static function provideNames(): array
    {
        return [['plain.txt', '', ''], ['0', '', ''], ['föö%.txt', '', 'f___.txt'], ["f\xff\0\x7f.txt", '', 'f___.txt'], ["trailing\n", '', 'trailing_'], ['föö', '0', '0']];
    }

    public function testDispositionRereadsHeadersAfterMakerReplacesThem()
    {
        $response = new BinaryFileResponse(__FILE__);
        $response->headers = $old = new class($response) extends ResponseHeaderBag {
            public function __construct(private BinaryFileResponse $response)
            {
                parent::__construct();
            }

            public function makeDisposition(string $disposition, string $filename, string $fallback = ''): string
            {
                $this->response->headers = new ResponseHeaderBag();

                return $filename;
            }
        };
        $response->setContentDisposition('attachment');
        self::assertFalse($old->has('Content-Disposition'));
        self::assertSame(basename(__FILE__), $response->headers->get('Content-Disposition'));
    }

    public function testAutoDateKeepsVirtualSetterAndNativeSelection()
    {
        $file = new class(__FILE__) extends File {
            public function getMTime(): int
            {
                return 123456;
            }
        };
        $response = new class($file, 200, [], false, null, false, false) extends BinaryFileResponse {
            public array $seen = [];

            public function setLastModified(?DateTimeInterface $date): static
            {
                $this->seen = [$date->getTimestamp(), in_array('symfony_rust_http_binary_modified', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return $this;
            }
        };
        self::assertSame($response, $response->setAutoLastModified());
        self::assertSame([123456, extension_loaded('symfony_rust')], $response->seen);
    }

    #[DataProvider('provideContent')]
    public function testContentValidationKeepsExactNullCheck(?string $content)
    {
        $response = new BinaryFileResponse(__FILE__);
        if (null === $content) {
            self::assertSame($response, $response->setContent(null));
        } else {
            try {
                $response->setContent($content);
                self::fail('Content must be rejected.');
            } catch (LogicException $error) {
                self::assertSame('The content cannot be set on a BinaryFileResponse instance.', $error->getMessage());
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_http_binary_content', array_column($error->getTrace(), 'function'), true));
            }
        }
        self::assertFalse($response->getContent());
    }

    public static function provideContent(): array
    {
        return [[null], [''], ['0']];
    }
}
