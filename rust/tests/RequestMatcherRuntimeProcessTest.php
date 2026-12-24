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

final class RequestMatcherRuntimeProcessTest extends TestCase
{
    public static function provideCases(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/Fixtures/MatcherRuntimeCases.json'), true, flags: \JSON_THROW_ON_ERROR) as $case => $expected) {
            yield $case => [$case, $expected];
        }
    }

    #[DataProvider('provideCases')]
    public function testIsolatedMatcherCallsAndLifetimes(string $case, array $expected)
    {
        $native = extension_loaded('symfony_rust');
        $command = [\PHP_BINARY, '-n'];
        $extension = getenv('SYMFONY_RUST_TEST_EXTENSION');
        self::assertNotFalse($extension);
        self::assertFileExists($extension);
        if ($native) {
            $command = [...$command, '-d', 'extension='.$extension];
        }
        $command = [...$command, __DIR__.'/../integration/matcher-runtime-cli.php', $case, __DIR__.'/../test-runtime/vendor/autoload.php'];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors.$output);
        self::assertSame('', $errors);
        $actual = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($native, $actual['native']);
        self::assertTrue($actual['sensitive']);
        self::assertSame($native ? $expected['routes'] : [], $actual['routes']);
        unset($actual['native'], $actual['sensitive'], $actual['routes']);
        self::assertSame($expected['expected'], $actual);
    }
}
