<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\FileBag;

final class FileBagBoundaryTest extends TestCase
{
    public function testConversionRetainsProtectedRecursionAndObjectIdentity()
    {
        $bag = new class extends FileBag {
            public array $frames = [];

            protected function convertFileInformation(array|UploadedFile $file): array|UploadedFile|null
            {
                $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::convertFileInformation($file);
            }
        };
        $file = new UploadedFile(__FILE__, 'file.php', null, 0, true);
        $bag->set('nested', ['first' => ['second' => $file]]);
        self::assertSame($file, $bag->get('nested')['first']['second']);
        self::assertCount(3, $bag->frames);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_set', $bag->frames[0], true));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_convert', $bag->frames[1], true));
    }

    public function testNormalizationRetainsProtectedRecursionAndDirectoryPaths()
    {
        $bag = new class extends FileBag {
            public array $frames = [];

            protected function fixPhpFilesArray(array $data): array
            {
                $this->frames[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::fixPhpFilesArray($data);
            }
        };
        $bag->set('upload', ['name' => ['child' => 'file.php'], 'full_path' => ['child' => 'directory/file.php'], 'tmp_name' => ['child' => __FILE__], 'type' => ['child' => 'text/plain'], 'size' => ['child' => 0], 'error' => ['child' => 0]]);
        self::assertSame('directory/file.php', $bag->get('upload')['child']->getClientOriginalPath());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_fix', $bag->frames[1], true));
    }

    public function testListFilteringKeepsGapsAndAssociativeEmptyEntries()
    {
        $bag = new FileBag(['list' => [null, 'kept', false, 0, '0', ''], 'map' => ['empty' => null, 'zero' => 0]]);
        self::assertSame([1 => 'kept'], $bag->get('list'));
        self::assertSame(['empty' => null, 'zero' => 0], $bag->get('map'));
    }

    public function testNoFileRequiresAnIntegerErrorAndMissingFullPathUsesName()
    {
        $info = ['error' => \UPLOAD_ERR_NO_FILE, 'name' => 'original', 'type' => '', 'tmp_name' => '', 'size' => 0];
        $bag = new FileBag(['empty' => $info]);
        self::assertNull($bag->get('empty'));
        $info['error'] = (string) \UPLOAD_ERR_NO_FILE;
        $bag->set('string', $info);
        self::assertInstanceOf(UploadedFile::class, $bag->get('string'));
        self::assertSame('original', $bag->get('string')->getClientOriginalName());
    }

    public function testBulkWritesKeepEarlierValuesOnFailure()
    {
        $bag = new FileBag(['old' => []]);
        try {
            $bag->replace(['first' => ['value'], 'bad' => null, 'last' => []]);
            self::fail('Validation must throw.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('An uploaded file must be an array or an instance of UploadedFile.', $error->getMessage());
            self::assertSame(['first' => ['value']], $bag->all());
            self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_set', array_column($error->getTrace(), 'function'), true));
        }
    }

    public function testConstructorStillCallsOverriddenReplace()
    {
        $bag = new class(['input' => []]) extends FileBag {
            public array $seen;

            public function replace(array $files = []): void
            {
                $this->seen = $files;
            }
        };
        self::assertSame(['input' => []], $bag->seen);
        $this->expectException(Error::class);
        $bag->all();
    }

    public function testNormalizationReadsArrayAccessOffsetsInNativeTraversal()
    {
        $errors = new class(['child' => \UPLOAD_ERR_NO_FILE]) extends ArrayObject {
            public array $frames;

            public function offsetGet(mixed $key): mixed
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::offsetGet($key);
            }
        };
        $bag = new FileBag(['files' => ['name' => ['child' => ''], 'type' => ['child' => ''], 'tmp_name' => ['child' => ''], 'size' => ['child' => 0], 'error' => $errors]]);
        self::assertSame(['child' => null], $bag->get('files'));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_file_fix', $errors->frames, true));
    }

    public function testConversionFailurePreservesPreviouslyStoredFile()
    {
        $error = new LogicException('Conversion failed.');
        $bag = new class($error) extends FileBag {
            public bool $fail = false;

            public function __construct(private LogicException $error)
            {
                parent::__construct(['file' => ['old']]);
            }

            protected function convertFileInformation(array|UploadedFile $file): array|UploadedFile|null
            {
                if ($this->fail) {
                    throw $this->error;
                }

                return parent::convertFileInformation($file);
            }
        };
        $bag->fail = true;
        try {
            $bag->set('file', ['new']);
            self::fail('Conversion must throw.');
        } catch (LogicException $caught) {
            self::assertSame($error, $caught);
            self::assertSame(['old'], $bag->get('file'));
        }
    }
}
