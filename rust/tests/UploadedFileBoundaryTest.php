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
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class UploadedFileBoundaryTest extends TestCase
{
    public function testConstructorPublishesPromotedModeBeforeNameAndKeepsRawPath()
    {
        $file = new class(__FILE__, "folder\\a\0\xff", '0', null, true) extends UploadedFile {
            public array $calls = [];

            protected function getName(string $name): string
            {
                $this->calls[] = [(new ReflectionProperty(UploadedFile::class, 'test'))->getValue($this), (new ReflectionProperty(UploadedFile::class, 'originalName'))->isInitialized($this), $name, in_array('symfony_rust_upload_init', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return 'overridden.ext';
            }
        };
        self::assertSame([[true, false, "folder\\a\0\xff", extension_loaded('symfony_rust')]], $file->calls);
        self::assertSame(['overridden.ext', 'ext', "folder/a\0\xff", 'application/octet-stream', 0, true], [$file->getClientOriginalName(), $file->getClientOriginalExtension(), $file->getClientOriginalPath(), $file->getClientMimeType(), $file->getError(), $file->isValid()]);
    }

    public function testNameFailureOnlyPublishesPromotedTestMode()
    {
        $file = new class(__FILE__, 'old', 'old/type', 3, false) extends UploadedFile {
            public bool $fail = false;

            protected function getName(string $name): string
            {
                if ($this->fail) {
                    throw new RuntimeException('Name failed.');
                }

                return parent::getName($name);
            }
        };
        $file->fail = true;
        try {
            $file->__construct('missing', 'new', 'new/type', 0, true);
            self::fail('The name getter must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Name failed.', $error->getMessage());
            self::assertSame(['old', 'old', 'old/type', 3, __FILE__, true], [$file->getClientOriginalName(), $file->getClientOriginalPath(), $file->getClientMimeType(), $file->getError(), $file->getPathname(), (new ReflectionProperty(UploadedFile::class, 'test'))->getValue($file)]);
        }
    }

    public function testFailedReinitializationPublishesMetadataButKeepsOldSplPath()
    {
        $file = new UploadedFile(__FILE__, 'old', 'old/type', null, true);
        try {
            $file->__construct(__DIR__.'/missing-upload-'.bin2hex(random_bytes(8)), 'new\\name.txt', 'new/type', null, false);
            self::fail('Construction must fail.');
        } catch (FileNotFoundException) {
            self::assertSame(['name.txt', 'new/name.txt', 'new/type', 0, __FILE__, false], [$file->getClientOriginalName(), $file->getClientOriginalPath(), $file->getClientMimeType(), $file->getError(), $file->getPathname(), $file->isValid()]);
        }
    }

    #[DataProvider('provideValidity')]
    public function testValidityUsesPrivateErrorAndShortCircuitsPathReads(int $error, bool $test, bool $expected, int $reads)
    {
        $file = new class(__FILE__, 'name', null, $error, $test) extends UploadedFile {
            public array $calls = [];

            public function getError(): int
            {
                throw new LogicException('Public error getter must not be called.');
            }

            public function getPathname(): string
            {
                $this->calls[] = in_array('symfony_rust_upload_valid', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

                return parent::getPathname();
            }
        };
        self::assertSame($expected, $file->isValid());
        self::assertSame(array_fill(0, $reads, extension_loaded('symfony_rust')), $file->calls);
    }

    public static function provideValidity(): array
    {
        return [[0, true, true, 0], [0, false, false, 1], [4, true, false, 0], [4, false, false, 0], [-1, false, false, 0]];
    }

    #[DataProvider('provideFailures')]
    public function testMoveSelectsExceptionFromPrivateErrorAfterVirtualValidity(int $code, string $suffix)
    {
        $file = new class(__FILE__, 'client', null, 0, true) extends UploadedFile {
            public int $nextError;
            public array $calls = [];

            public function isValid(): bool
            {
                $this->calls[] = in_array('symfony_rust_upload_move', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
                (new ReflectionProperty(UploadedFile::class, 'error'))->setValue($this, $this->nextError);

                return false;
            }

            protected function getTargetFile(string $directory, ?string $name = null): File
            {
                throw new LogicException('An invalid upload has no target.');
            }
        };
        $file->nextError = $code;
        try {
            $file->move('unused');
            self::fail('The upload must be invalid.');
        } catch (FileException $error) {
            self::assertSame('Symfony\\Component\\HttpFoundation\\File\\Exception\\'.$suffix, $error::class);
            self::assertSame([extension_loaded('symfony_rust')], $file->calls);
        }
    }

    public static function provideFailures(): array
    {
        return [[1, 'IniSizeFileException'], [2, 'FormSizeFileException'], [3, 'PartialFileException'], [4, 'NoFileException'], [6, 'NoTmpDirFileException'], [7, 'CannotWriteFileException'], [8, 'ExtensionFileException'], [0, 'FileException'], [5, 'FileException'], [-1, 'FileException']];
    }

    public function testErrorMessageCapturesCodeBeforeFilenameAndCallsUnusedFilename()
    {
        $file = new class('', 'name', null, 4) extends UploadedFile {
            public array $calls = [];

            public function getClientOriginalName(): string
            {
                $this->calls[] = in_array('symfony_rust_upload_message', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
                (new ReflectionProperty(UploadedFile::class, 'error'))->setValue($this, 0);

                return 'changed';
            }
        };
        self::assertSame('No file was uploaded.', $file->getErrorMessage());
        self::assertSame('', $file->getErrorMessage());
        self::assertSame([extension_loaded('symfony_rust')], $file->calls);
    }

    public function testIniMessageUsesSelfMaximumInsteadOfSubclassOverride()
    {
        $file = new class('', 'name', null, 1) extends UploadedFile {
            public static function getMaxFilesize(): int|float
            {
                throw new LogicException('Subclass maximum must not be called.');
            }
        };
        self::assertSame(sprintf('The file "name" exceeds your upload_max_filesize ini directive (limit is %d KiB).', UploadedFile::getMaxFilesize() / 1024), $file->getErrorMessage());
    }

    public function testMoveReadsTestModeAfterVirtualValidity()
    {
        $path = tempnam(sys_get_temp_dir(), 'sf-upload-');
        $directory = realpath(sys_get_temp_dir()).'/sf-upload-target-'.bin2hex(random_bytes(8));
        file_put_contents($path, "a\0\xff");
        $file = new class($path, 'source', null, 0, false) extends UploadedFile {
            public function isValid(): bool
            {
                (new ReflectionProperty(UploadedFile::class, 'test'))->setValue($this, true);

                return true;
            }
        };
        try {
            $target = $file->move($directory, '..\\0');
            self::assertSame([File::class, '0', "a\0\xff", false], [$target::class, $target->getFilename(), $target->getContent(), file_exists($path)]);
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
            if (file_exists($directory.'/0')) {
                unlink($directory.'/0');
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testRealTransferFailureRestoresHandlerAndReleasesFreshTarget()
    {
        $weak = null;
        $file = new class(__FILE__, $weak) extends UploadedFile {
            public function __construct(string $path, public ?WeakReference &$weak)
            {
                parent::__construct($path, 'name');
            }

            public function isValid(): bool
            {
                return true;
            }

            protected function getTargetFile(string $directory, ?string $name = null): File
            {
                $target = new File('unused', false);
                $this->weak = WeakReference::create($target);

                return $target;
            }

            public function getPathname(): string
            {
                throw new RuntimeException('Source path failed.');
            }
        };
        $calls = [];
        set_error_handler(static function ($level, $message) use (&$calls) {
            $calls[] = $message;

            return true;
        });
        $ignore = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                $file->move('unused');
                self::fail('The getter must fail.');
            } catch (RuntimeException $error) {
                self::assertSame('Source path failed.', $error->getMessage());
                self::assertNull($weak->get());
            }
            trigger_error('outer handler', \E_USER_NOTICE);
            self::assertSame(['outer handler'], $calls);
        } finally {
            ini_set('zend.exception_ignore_args', $ignore);
            restore_error_handler();
        }
    }
}
