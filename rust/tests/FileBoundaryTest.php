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
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Mime\MimeTypes;

final class FileBoundaryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()).'/sf-file-boundary-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    #[DataProvider('provideNames')]
    public function testNamesKeepBytesAndBothSeparators(string $input, string $expected)
    {
        self::assertSame($expected, (new ReflectionMethod(File::class, 'getName'))->invoke(new File(__FILE__), $input));
    }

    public static function provideNames(): array
    {
        return [['..\\a/b', 'b'], ['a/', ''], ['0', '0'], ['a\\', ''], ['C:\\foo\\bar', 'bar'], ["a\0/\xff", "\xff"], ["\xff\\a\0", "a\0"], ['a//b', 'b']];
    }

    public function testConstructionKeepsOptionalExistenceGuard()
    {
        $path = $this->directory.'/missing';
        self::assertSame($path, (new File($path, false))->getPathname());
        try {
            new File($path);
            self::fail('The file must be missing.');
        } catch (FileNotFoundException $error) {
            self::assertSame('The file "'.$path.'" does not exist', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_init', array_column($error->getTrace(), 'function'), true));
        }
    }

    #[DataProvider('provideContents')]
    public function testContentKeepsEmptyZeroAndBinaryStrings(string $content)
    {
        $path = $this->directory.'/data';
        file_put_contents($path, $content);
        self::assertSame($content, (new File($path))->getContent());
    }

    public static function provideContents(): array
    {
        return [[''], ['0'], ["a\0\xff\r\nb"]];
    }

    public function testContentKeepsRegisteredStreamWrappers()
    {
        self::assertSame("a\0\xffb", (new File('data://text/plain;base64,YQD/Yg==', false))->getContent());
    }

    public function testContentFailureReadsPathAgainForTheException()
    {
        $file = new class($this->directory.'/missing', false) extends File {
            public int $reads = 0;

            public function getPathname(): string
            {
                return parent::getPathname().(++$this->reads);
            }
        };
        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings) {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            try {
                $file->getContent();
                self::fail('Reading must fail.');
            } catch (FileException $error) {
                self::assertSame('Could not get the content of the file "'.$this->directory.'/missing2".', $error->getMessage());
                self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_content', array_column($error->getTrace(), 'function'), true));
            }
        } finally {
            restore_error_handler();
        }
        self::assertSame(2, $file->reads);
        self::assertCount(1, $warnings);
        self::assertSame(\E_WARNING, $warnings[0][0]);
        self::assertStringContainsString('/missing1', $warnings[0][1]);
    }

    public function testMoveCreatesDirectoriesUsesProtectedHooksAndReturnsBaseFile()
    {
        $path = $this->directory.'/source';
        file_put_contents($path, "0\xff");
        $file = new class($path) extends File {
            public array $calls = [];

            protected function getName(string $name): string
            {
                $this->calls[] = ['name', $name];

                return parent::getName($name);
            }

            protected function getTargetFile(string $directory, ?string $name = null): File
            {
                $this->calls[] = ['target', in_array('symfony_rust_file_move', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                return parent::getTargetFile($directory, $name);
            }
        };
        $target = $file->move($this->directory.'/new/nested//', '..\\0');
        self::assertSame(File::class, $target::class);
        self::assertSame($this->directory.'/new/nested/0', $target->getPathname());
        self::assertSame("0\xff", $target->getContent());
        self::assertFileDoesNotExist($path);
        self::assertSame($path, $file->getPathname());
        self::assertSame([['target', extension_loaded('symfony_rust')], ['name', '..\\0']], $file->calls);
    }

    public function testTargetDistinguishesNullEmptyAndZeroNames()
    {
        $file = new class(__FILE__) extends File {
            public array $calls = [];

            public function getBasename(string $suffix = ''): string
            {
                $this->calls[] = 'base';

                return 'basename';
            }

            protected function getName(string $name): string
            {
                $this->calls[] = ['name', $name];

                return $name;
            }
        };
        $method = new ReflectionMethod(File::class, 'getTargetFile');
        self::assertSame($this->directory.'/basename', $method->invoke($file, $this->directory, null)->getPathname());
        self::assertSame($this->directory, $method->invoke($file, $this->directory, '')->getPathname());
        self::assertSame($this->directory.'/0', $method->invoke($file, $this->directory, '0')->getPathname());
        self::assertSame(['base', ['name', ''], ['name', '0']], $file->calls);
    }

    public function testTargetRejectsAnExistingFileBeforeSelectingName()
    {
        $path = $this->directory.'/file';
        file_put_contents($path, 'x');
        try {
            (new ReflectionMethod(File::class, 'getTargetFile'))->invoke(new File(__FILE__), $path, 'name');
            self::fail('A file cannot be a directory.');
        } catch (FileException $error) {
            self::assertSame('Unable to create the "'.$path.'" directory: a similarly-named file exists.', $error->getMessage());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_target', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testMoveFailureRestoresHandlerAndReleasesFreshTarget()
    {
        $weak = null;
        $file = new class(__FILE__, $weak) extends File {
            public function __construct(string $path, public ?WeakReference &$weak)
            {
                parent::__construct($path);
            }

            protected function getTargetFile(string $directory, ?string $name = null): File
            {
                $target = new File($directory.'/target', false);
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
                $file->move($this->directory);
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

    public function testMimeProvidersKeepReceiverAndGetterEvaluationOrder()
    {
        $saved = MimeTypes::getDefault();
        $calls = [];
        $make = static function ($id) use (&$calls) {
            $provider = new MimeTypes(['test/type' => [$id], 'client/type' => [$id]]);
            $provider->registerGuesser(new class($id, $calls) implements MimeTypeGuesserInterface {
                public function __construct(public string $id, public array &$calls)
                {
                }

                public function isGuesserSupported(): bool
                {
                    return true;
                }

                public function guessMimeType(string $path): ?string
                {
                    $this->calls[] = [$this->id, 'guess', in_array('symfony_rust_file_mime', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)];

                    return 'test/'.$this->id;
                }
            });

            return $provider;
        };
        $a = $make('a');
        $b = $make('b');
        $file = new class(__FILE__, $b, $calls) extends File {
            public function __construct(string $path, public MimeTypes $next, public array &$calls)
            {
                parent::__construct($path);
            }

            public function getPathname(): string
            {
                $this->calls[] = ['path'];
                MimeTypes::setDefault($this->next);

                return parent::getPathname();
            }
        };
        $guess = new class(__FILE__, $b, $calls) extends File {
            public function __construct(string $path, public MimeTypes $next, public array &$calls)
            {
                parent::__construct($path);
            }

            public function getMimeType(): ?string
            {
                $this->calls[] = ['mime'];
                MimeTypes::setDefault($this->next);

                return 'test/type';
            }
        };
        $client = new class(__FILE__, $b, $calls) extends UploadedFile {
            public function __construct(string $path, public MimeTypes $next, public array &$calls)
            {
                parent::__construct($path, 'name', null, null, true);
            }

            public function getClientMimeType(): string
            {
                $this->calls[] = ['client'];
                MimeTypes::setDefault($this->next);

                return 'client/type';
            }
        };
        try {
            MimeTypes::setDefault($a);
            self::assertSame('test/a', $file->getMimeType());
            MimeTypes::setDefault($a);
            self::assertSame('b', $guess->guessExtension());
            MimeTypes::setDefault($a);
            self::assertSame('a', $client->guessClientExtension());
            self::assertSame([['path'], ['a', 'guess', extension_loaded('symfony_rust')], ['mime'], ['client']], $calls);
        } finally {
            MimeTypes::setDefault($saved);
        }
    }
}
