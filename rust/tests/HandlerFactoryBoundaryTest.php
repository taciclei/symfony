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
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\SessionHandlerFactory;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;

require_once __DIR__.'/Fixtures/HandlerFactoryFunctions.php';

final class HandlerFactoryBoundaryTest extends TestCase
{
    private string $directory;
    private string $savePath;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sf_native_handler_'.bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->savePath = ini_get('session.save_path');
        $GLOBALS['handler_factory_boundary'] = ['events' => [], 'hooks' => [], 'target' => '', 'observed' => false];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['handler_factory_boundary']);
        ini_set('session.save_path', $this->savePath);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public static function providePaths(): array
    {
        return [['', ''], ['0;', '0;'], ['2;0600;', '2;0600;'], ['2;;', '2;;']];
    }

    #[DataProvider('providePaths')]
    public function testConstructorCreatesTheLastPathAndKeepsTheFullIniValue(string $prefix, string $expected)
    {
        $this->target('symfony_rust_native_file_construct');
        $path = $this->directory.'/nested/café';
        new NativeFileSessionHandler($prefix.$path);
        self::assertDirectoryExists($path);
        self::assertSame($expected.$path, ini_get('session.save_path'));
        self::assertSame('files', ini_get('session.save_handler'));
        self::assertCount(1, array_filter($this->events(), static fn ($event) => 'mkdir' === $event[0]));
        $this->native();
    }

    public function testDefaultPathAndExistingDirectoryDoNotRewriteIni()
    {
        ini_set('session.save_path', '2;0600;'.$this->directory);
        $this->target('symfony_rust_native_file_construct');
        new NativeFileSessionHandler();
        self::assertSame(['count', 'tail', 'trim', 'directory'], array_column($this->events(), 0));
        $this->native();
    }

    public static function provideEmptyPaths(): array
    {
        return [[''], ['0'], ['2;'], ['2;0600;']];
    }

    #[DataProvider('provideEmptyPaths')]
    public function testFalseyDirectoriesDoNotCallFilesystemFunctions(string $path)
    {
        $this->target('symfony_rust_native_file_construct');
        new NativeFileSessionHandler($path);
        self::assertSame($path, ini_get('session.save_path'));
        self::assertSame([], array_values(array_filter(array_column($this->events(), 0), static fn ($event) => in_array($event, ['directory', 'mkdir'], true))));
        $this->native();
    }

    public function testTooManySeparatorsFailBeforeFilesystemOrIniMutation()
    {
        $this->target('symfony_rust_native_file_construct');
        try {
            new NativeFileSessionHandler('1;2;3;'.$this->directory);
            self::fail('Expected invalid path.');
        } catch (InvalidArgumentException $error) {
            self::assertSame("Invalid argument \$savePath '1;2;3;".$this->directory."'.", $error->getMessage());
        }
        self::assertSame(['count'], array_column($this->events(), 0));
        self::assertSame($this->savePath, ini_get('session.save_path'));
        $this->native();
    }

    public function testDirectoryCreationFailureKeepsThePreviousIniPath()
    {
        file_put_contents($this->directory.'/file', 'data');
        $path = $this->directory.'/file/child';
        try {
            new NativeFileSessionHandler($path);
            self::fail('Expected directory error.');
        } catch (RuntimeException $error) {
            self::assertSame('Session Storage was not able to create directory "'.$path.'".', $error->getMessage());
        }
        self::assertSame(['count', 'directory', 'mkdir', 'directory'], array_column($this->events(), 0));
        self::assertSame($this->savePath, ini_get('session.save_path'));
    }

    public function testClearingUsesTheFixedPrefixRecursivelyAndRetainsOtherFiles()
    {
        mkdir($this->directory.'/nested');
        foreach (['sess_one', 'sess_', 'keep', 'nested/sess_two', 'nested/SESSION', 'nested/Sess_three'] as $name) {
            file_put_contents($this->directory.'/'.$name, 'payload');
        }
        $handler = new NativeFileSessionHandler('2;0600;'.$this->directory);
        $GLOBALS['handler_factory_boundary']['events'] = [];
        $this->target('symfony_rust_native_file_clear');
        $handler->clear();
        foreach (['sess_one', 'sess_', 'nested/sess_two'] as $name) {
            self::assertFileDoesNotExist($this->directory.'/'.$name);
        }
        foreach (['keep', 'nested/SESSION', 'nested/Sess_three'] as $name) {
            self::assertFileExists($this->directory.'/'.$name);
        }
        self::assertCount(3, array_filter($this->events(), static fn ($event) => 'unlink' === $event[0]));
        $this->native();
    }

    public function testClearingAFileSymlinkUsesItsRealPath()
    {
        file_put_contents($this->directory.'/target', 'payload');
        symlink($this->directory.'/target', $this->directory.'/sess_link');
        $handler = new NativeFileSessionHandler($this->directory);
        $handler->clear();
        self::assertFileDoesNotExist($this->directory.'/target');
        self::assertTrue(is_link($this->directory.'/sess_link'));
    }

    public function testClearingPropagatesUnlinkFailureBeforeFurtherIteration()
    {
        foreach (['sess_one', 'sess_two'] as $name) {
            file_put_contents($this->directory.'/'.$name, 'payload');
        }
        $handler = new NativeFileSessionHandler($this->directory);
        $GLOBALS['handler_factory_boundary']['hooks']['unlink'] = static function () { throw new RuntimeException('Unlink failed.'); };
        try {
            $handler->clear();
            self::fail('Expected unlink error.');
        } catch (RuntimeException $error) {
            self::assertSame('Unlink failed.', $error->getMessage());
        }
        self::assertFileExists($this->directory.'/sess_one');
        self::assertFileExists($this->directory.'/sess_two');
        self::assertCount(1, array_filter($this->events(), static fn ($event) => 'unlink' === $event[0]));
    }

    public static function provideFileDsns(): array
    {
        return [[''], ['/nested'], ['/raw%2Fname'], ['/café'], ['/query?ttl=7']];
    }

    #[DataProvider('provideFileDsns')]
    public function testFileFactoryKeepsPathBytesAndUsesStrictWrapping(string $suffix)
    {
        ini_set('session.save_path', $this->directory);
        $this->target('symfony_rust_handler_factory_create');
        $handler = SessionHandlerFactory::createHandler('file://'.('' === $suffix ? '' : $this->directory.$suffix));
        self::assertInstanceOf(StrictSessionHandler::class, $handler);
        self::assertTrue($handler->isWrapper());
        self::assertSame($this->directory.$suffix, ini_get('session.save_path'));
        self::assertDirectoryExists($this->directory.$suffix);
        $this->native();
    }

    public static function provideSqlDsns(): array
    {
        return [['sqlite:///:memory:'], ['sqlite3:///:memory:'], ['mysql://user:pass@localhost/db'], ['mysql2://user:pass@localhost/db'], ['pgsql://localhost/db'], ['postgres://localhost/db'], ['postgresql://localhost/db'], ['mssql://localhost/db'], ['sqlsrv://localhost/db']];
    }

    #[DataProvider('provideSqlDsns')]
    public function testSqlFactoryUsesQueryOptionsWhenUrlParsingSucceeds(string $dsn)
    {
        $this->target('symfony_rust_handler_factory_create');
        $handler = SessionHandlerFactory::createHandler($dsn.'?db_table=from_query&ttl=9', ['db_table' => 'explicit', 'ttl' => 12, 'db_id_col' => 'custom_id']);
        self::assertInstanceOf(PdoSessionHandler::class, $handler);
        self::assertSame(str_contains($dsn, ':///:memory:') ? 'explicit' : 'from_query', (new ReflectionProperty(PdoSessionHandler::class, 'table'))->getValue($handler));
        self::assertSame(str_contains($dsn, ':///:memory:') ? 12 : 9, (new ReflectionProperty(PdoSessionHandler::class, 'ttl'))->getValue($handler));
        self::assertSame('custom_id', (new ReflectionProperty(PdoSessionHandler::class, 'idCol'))->getValue($handler));
        $this->native();
    }

    public function testTtlClosureOverridesQueryDataWithoutChangingCallerOptions()
    {
        $ttl = static fn () => 23;
        $table = 'explicit';
        $options = ['ttl' => $ttl, 'db_table' => &$table];
        $handler = SessionHandlerFactory::createHandler('sqlite:///:memory:?ttl=9', $options);
        self::assertSame($ttl, (new ReflectionProperty(PdoSessionHandler::class, 'ttl'))->getValue($handler));
        self::assertSame(['ttl' => $ttl, 'db_table' => 'explicit'], $options);
        self::assertSame('explicit', $table);
    }

    public function testPdoObjectIgnoresFactoryOptions()
    {
        $pdo = new PDO('sqlite::memory:');
        $handler = SessionHandlerFactory::createHandler($pdo, ['db_table' => 'ignored', 'ttl' => 19]);
        self::assertSame($pdo, (new ReflectionProperty(PdoSessionHandler::class, 'pdo'))->getValue($handler));
        self::assertSame('sessions', (new ReflectionProperty(PdoSessionHandler::class, 'table'))->getValue($handler));
        self::assertNull((new ReflectionProperty(PdoSessionHandler::class, 'ttl'))->getValue($handler));
        self::assertSame([], $this->events());
    }

    public static function provideUnsupported(): array
    {
        return [[''], ['REDIS://localhost'], ['unsupported://user:secret@localhost'], ['file:wrong']];
    }

    #[DataProvider('provideUnsupported')]
    public function testUnsupportedDsnsKeepTheOriginalErrorAndSensitiveArguments(string $dsn)
    {
        ini_set('zend.exception_ignore_args', '0');
        $this->target('symfony_rust_handler_factory_create');
        try {
            SessionHandlerFactory::createHandler($dsn);
            self::fail('Expected unsupported DSN.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('No session handler supports the given DSN.', $error->getMessage());
            $frames = [];
            foreach ($error->getTrace() as $frame) {
                $frames[] = $frame;
                if (SessionHandlerFactory::class === ($frame['class'] ?? null) && 'createHandler' === $frame['function']) {
                    break;
                }
            }
            self::assertStringNotContainsString('secret', json_encode($frames, \JSON_THROW_ON_ERROR));
        }
        $this->native();
    }

    private function target(string $name): void
    {
        $GLOBALS['handler_factory_boundary']['target'] = $name;
    }

    private function events(): array
    {
        return $GLOBALS['handler_factory_boundary']['events'];
    }

    private function native(): void
    {
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['handler_factory_boundary']['observed']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['handler_factory_boundary']['sensitive'] ?? false);
    }
}
