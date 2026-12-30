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
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

final class StartupTraitsTest extends TestCase
{
    #[DataProvider('provideClasses')]
    public function testTraitsComeFromOneSource(string $class)
    {
        $native = \defined('SYMFONY_RUST_TRAITS_1');
        $traits = (new ReflectionClass($class))->getTraits();
        self::assertNotEmpty($traits);

        $unexpected = [];
        foreach ($traits as $name => $trait) {
            // This trait calls Rust from PHP, so its file is always needed.
            if (!str_ends_with($name, '\RequestNetworkMethods') && $native !== $trait->isInternal()) {
                $unexpected[] = $name;
            }
        }
        self::assertSame([], $unexpected);
    }

    public static function provideClasses(): iterable
    {
        foreach ([Container::class, EventDispatcher::class, GenericEvent::class, Request::class, RequestStack::class, Response::class] as $class) {
            yield $class => [$class];
        }
    }

    public function testClassesThatAreNoLongerLoadedAtStartupStillWork()
    {
        $request = Request::create('/', server: ['HTTP_ACCEPT' => 'text/plain;q=0.5, text/html']);
        self::assertSame(['text/html', 'text/plain'], $request->getAcceptableContentTypes());

        $response = new Response();
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', 'a b.txt'));
        self::assertSame('attachment; filename="a b.txt"', $response->headers->get('Content-Disposition'));
    }

    public function testResetFollowsThePropertyWhenAReferenceReplacesItsValue()
    {
        $property = new ReflectionProperty(Request::class, 'formats');
        $original = $property->getValue();
        $bind = Closure::bind(static function (&$map) {
            self::$formats = &$map;
        }, null, Request::class);
        $stack = new RequestStack();

        try {
            foreach ([1, 2, 3] as $round) {
                $property->setValue(null, ['round' => [$round]]);
                $stack->resetRequestFormats();
                self::assertNull($property->getValue());

                $map = ['reference' => [$round]];
                $bind($map);
                $stack->resetRequestFormats();
                self::assertNull($map);
                self::assertNull($property->getValue());
                unset($map);
            }

            $holder = new class {
                public array $map = ['kept'];
            };
            $bind($holder->map);
            try {
                $stack->resetRequestFormats();
                self::fail('A typed array reference must reject null.');
            } catch (TypeError $error) {
                self::assertStringContainsString('Cannot assign null to reference held by property', $error->getMessage());
            }
            self::assertSame(['kept'], $holder->map);
        } finally {
            $restored = $original;
            $bind($restored);
        }
    }
}
