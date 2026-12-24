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
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\Config\Resource\GlobResource;

final class ConfigDirectoriesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()).'/sf-directories-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/src/.hidden', recursive: true);
        foreach (['src/A.php', 'src/été.php', 'src/notes.txt', 'src/.hidden/B.php'] as $file) {
            file_put_contents($this->root.'/'.$file, $file);
            touch($this->root.'/'.$file, 1000);
        }
        symlink('missing', $this->root.'/broken');
        foreach (['/src/.hidden', '/src', ''] as $directory) {
            touch($this->root.$directory, 1000);
        }
        clearstatcache();
    }

    protected function tearDown(): void
    {
        chmod($this->root.'/src/.hidden', 0o755);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[DataProvider('patterns')]
    public function testChangesAreLimitedToThePattern(?string $pattern, bool $text, bool $php)
    {
        $resource = new DirectoryResource($this->root, $pattern);
        self::assertTrue($resource->isFresh(1000));
        self::assertTrue($resource->isFresh(1001));
        self::assertFalse($resource->isFresh(999));
        foreach (['notes.txt' => $text, 'été.php' => $php] as $file => $watched) {
            touch($this->root.'/src/'.$file, 2000);
            clearstatcache();
            self::assertSame(!$watched, $resource->isFresh(1500));
            touch($this->root.'/src/'.$file, 1000);
            clearstatcache();
        }
    }

    public static function patterns(): iterable
    {
        yield 'none' => [null, true, true];
        yield 'empty' => ['', true, true];
        yield 'extension' => ['/\.php$/', false, true];
        yield 'unicode' => ['/^\p{Ll}+\.php$/u', false, true];
        yield 'base name' => ['/^src/', false, false];
    }

    public function testAnUnreadableDirectoryIsReported()
    {
        chmod($this->root.'/src/.hidden', 0);
        if (is_readable($this->root.'/src/.hidden')) {
            self::markTestSkipped('This user can read every directory.');
        }
        $resource = new DirectoryResource($this->root);
        // A more recent entry before the directory answers first.
        self::assertFalse($resource->isFresh(999));
        $this->expectException(UnexpectedValueException::class);
        $resource->isFresh(1001);
    }

    #[DataProvider('globs')]
    public function testGlobsTrackVisibleMatchingFiles(string $pattern, bool $php, bool $text)
    {
        $glob = fn () => unserialize(serialize(new GlobResource($this->root, $pattern, true, false, [$this->root.'/src/excluded' => true])));
        $resource = $glob();
        mkdir($this->root.'/src/excluded');
        foreach (['.new.php', 'excluded/new.php'] as $ignored) {
            touch($this->root.'/src/'.$ignored);
            self::assertTrue($resource->isFresh(0));
        }
        foreach (['new.txt' => $text, 'new.php' => $php] as $file => $matched) {
            $resource = $glob();
            touch($this->root.'/src/'.$file);
            self::assertSame(!$matched, $resource->isFresh(0));
        }
    }

    public static function globs(): iterable
    {
        yield 'all' => ['', true, true];
        yield 'directory' => ['/src', true, true];
        yield 'extension' => ['/**/*.php', true, false];
    }
}
