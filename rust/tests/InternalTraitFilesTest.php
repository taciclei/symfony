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
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class InternalTraitFilesTest extends TestCase
{
    /**
     * Loads one class first, then includes every file of traits again.
     */
    private const REPEAT = <<<'PHP'
        require $argv[1];
        class_exists($argv[2]) || exit('missing class');
        foreach (['DependencyInjection', 'EventDispatcher', 'HttpFoundation'] as $component) {
            $class = 'Symfony\Component\\'.$component.'\\'.['DependencyInjection' => 'Container', 'EventDispatcher' => 'EventDispatcher', 'HttpFoundation' => 'Request'][$component];
            foreach (glob(dirname((new ReflectionClass($class))->getFileName()).'/Internal/*.php') as $file) {
                require $file;
            }
            class_exists('Symfony\Component\\'.$component.'\Internal\PhpMethods') && exit('unexpected class');
        }
        echo 'done';
        PHP;

    /**
     * An extension that is older than its marker supplies some traits, but not all of them.
     */
    private const OLDER = <<<'PHP'
        namespace Symfony\Component\HttpFoundation\Internal {
            trait CacheControlMethods {
                public function hasCacheControlDirective(string $key): bool { return 'older' === $key; }
                public function getCacheControlDirective(string $key): bool|string|null { return null; }
            }
        }
        namespace Symfony\Component\EventDispatcher\Internal {
            trait ArgumentReads {
                public function getArgument(string $key): mixed { return 'older'; }
                public function hasArgument(string $key): bool { return true; }
            }
        }
        namespace {
            require $argv[1];
            $request = Symfony\Component\HttpFoundation\Request::create('https://example.com/?a=1', 'POST');
            $stack = new Symfony\Component\HttpFoundation\RequestStack([$request]);
            $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
            $dispatcher->addListener('event', static function ($event) { $event->setArgument('called', true); });
            $event = $dispatcher->dispatch(new Symfony\Component\EventDispatcher\GenericEvent(), 'event');
            echo json_encode([
                $request->getMethod(), $request->getHost(), $request->isSecure(), $request->query->all(),
                $request === $stack->getCurrentRequest(), $request->headers->hasCacheControlDirective('older'),
                $event->getArguments(), $event->getArgument('called'), count($dispatcher->getListeners()),
            ]);
        }
        PHP;

    #[DataProvider('provideClasses')]
    public function testFilesCanBeIncludedAgain(string $class)
    {
        $extension = \extension_loaded('symfony_rust') ? ['-d', 'extension='.(getenv('SYMFONY_RUST_TEST_EXTENSION') ?: 'symfony_rust')] : [];

        self::assertSame([0, 'done'], $this->execute([...$extension, '-r', self::REPEAT], $class));
    }

    public static function provideClasses(): iterable
    {
        foreach ([Container::class, EventDispatcher::class, Request::class, RequestStack::class] as $class) {
            yield $class => [$class];
        }
    }

    public function testMissingTraitsAreDeclaredNextToTheOnesOfAnOlderExtension()
    {
        self::assertSame([0, '["POST","example.com",true,{"a":"1"},true,true,{"called":true},"older",1]'], $this->execute(['-r', self::OLDER]));
    }

    private function execute(array $arguments, string ...$values): array
    {
        $command = [\PHP_BINARY, '-n', '-d', 'display_errors=1', '-d', 'log_errors=0', ...$arguments, __DIR__.'/../test-runtime/vendor/autoload.php', ...$values];
        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}
