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

/**
 * A fatal error drops the frames of a first dispatch without ending it.
 * The shutdown functions can still use the same dispatcher.
 */
final class CompiledFatalErrorTest extends TestCase
{
    private const SCRIPT = <<<'PHP'
        require $argv[1];

        final class Listener
        {
            public static bool $failed = false;

            public function __construct(private string $id)
            {
            }

            public function run(): void
            {
                echo $this->id, "\n";
                if ('b' === $this->id && !self::$failed) {
                    self::$failed = true;
                    ini_set('memory_limit', '16M');
                    str_repeat('x', 1 << 26);
                }
            }
        }

        $locator = new class implements Psr\Container\ContainerInterface {
            public function get(string $id): object
            {
                echo 'get ', $id, "\n";

                return new Listener($id);
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $dispatcher = new Symfony\Component\EventDispatcher\CompiledEventDispatcher([
            'one' => [[['a', 'run'], ['b', 'run'], ['c', 'run']]],
            'two' => [[['c', 'run'], ['a', 'run']]],
        ], $locator);
        register_shutdown_function(static function () use ($dispatcher): void {
            ini_set('memory_limit', '-1');
            foreach (['two', 'one', 'one', 'two'] as $event) {
                echo $event, "\n";
                $dispatcher->dispatch(new stdClass(), $event);
            }
        });
        $run = static fn () => $dispatcher->dispatch(new stdClass(), 'one');
        'fiber' === $argv[2] ? (new Fiber($run))->start() : $run();
        PHP;

    #[DataProvider('provideCallers')]
    public function testShutdownFunctionsDispatchAfterAFatalError(string $caller)
    {
        $command = [\PHP_BINARY, '-n', '-d', 'display_errors=0', '-d', 'log_errors=0'];
        if (extension_loaded('symfony_rust')) {
            $command = [...$command, '-d', 'extension='.getenv('SYMFONY_RUST_TEST_EXTENSION')];
        }
        $process = proc_open([...$command, '-r', self::SCRIPT, __DIR__.'/../test-runtime/vendor/autoload.php', $caller], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(255, proc_close($process), $output);
        self::assertSame(['get a', 'a', 'get b', 'b', 'two', 'get c', 'c', 'a', 'one', 'a', 'b', 'c', 'one', 'a', 'b', 'c', 'two', 'c', 'a'], explode("\n", rtrim($output)));
    }

    /** @return iterable<string, array{string}> */
    public static function provideCallers(): iterable
    {
        yield 'main program' => ['main'];
        yield 'fiber' => ['fiber'];
    }
}
