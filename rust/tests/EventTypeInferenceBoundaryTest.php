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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

final class EventTypeInferenceBoundaryTest extends TestCase
{
    #[DataProvider('methods')]
    public function testTypeInferencePreservesReflectionRules(string $method, ?array $expected)
    {
        $container = new class extends ContainerBuilder {
            public array $frames = [];

            public function getReflectionClass(?string $class, bool $throw = true): ?ReflectionClass
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::getReflectionClass($class, $throw);
            }
        };
        $container->register('event_dispatcher', EventDispatcher::class);
        $container->register('listener', InferredBoundaryListener::class)->addTag('kernel.event_listener', ['method' => $method]);
        try {
            (new RegisterListenersPass())->process($container);
            self::assertNotNull($expected);
            $calls = $container->getDefinition('event_dispatcher')->getMethodCalls();
            self::assertSame($expected, array_map(static fn ($call) => $call[1][0], $calls));
        } catch (InvalidArgumentException $error) {
            self::assertNull($expected);
            self::assertSame('Service "listener" must define the "event" attribute on "kernel.event_listener" tags.', $error->getMessage());
            self::assertSame([], $container->getDefinition('event_dispatcher')->getMethodCalls());
        }
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_infer_events', $container->frames, true));
    }

    public static function methods(): iterable
    {
        yield ['named', [stdClass::class]];
        yield ['nullable', [stdClass::class]];
        yield ['union', [stdClass::class]];
        yield ['dnf', [stdClass::class]];
        yield ['intersection', null];
        yield ['builtin', null];
        yield ['base', null];
        yield ['untyped', null];
        yield ['empty', null];
        yield ['missing', null];
    }
}

final class InferredBoundaryListener
{
    public function named(stdClass $event): void
    {
    }

    public function nullable(?stdClass $event): void
    {
    }

    public function union(stdClass|Event|null $event): void
    {
    }

    public function dnf((Countable&Iterator)|stdClass $event): void
    {
    }

    public function intersection(Countable&Iterator $event): void
    {
    }

    public function builtin(string $event): void
    {
    }

    public function base(Event $event): void
    {
    }

    public function untyped($event): void
    {
    }

    public function empty(): void
    {
    }
}
