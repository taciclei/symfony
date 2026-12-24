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
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;

final class KernelArgumentFactoryTest extends TestCase
{
    public function testTheCalledAndDeclaringScopesStayDistinct()
    {
        $base = new FactoryParentController();
        $child = new FactoryChildController();
        $factory = new ArgumentMetadataFactory();
        foreach ([$base, $child, $base, $child] as $object) {
            $arguments = $factory->createArgumentMetadata([$object, 'view']);
            self::assertSame($object::class.'::view', $arguments[0]->getControllerName());
            self::assertSame(FactoryParentController::class, $arguments[0]->getType());
            self::assertTrue($arguments[1]->isVariadic());
            self::assertTrue($arguments[1]->isNullable());
            $again = $factory->createArgumentMetadata($object->view(...));
            self::assertEquals($arguments, $again);
            self::assertNotSame($arguments[0], $again[0]);
        }
    }

    public function testEachMethodReflectorKeepsItsOwnIdentity()
    {
        $child = new FactoryChildController();
        $factory = new ArgumentMetadataFactory();
        $action = [$child, 'view'];
        $method = new ReflectionMethod($child, 'view');
        $function = new ReflectionFunction($child->view(...));
        foreach ([$function, $method, null, $method, $function] as $reflector) {
            $name = $reflector === $method ? FactoryParentController::class : FactoryChildController::class;
            $result = $factory->createArgumentMetadata($action, $reflector);
            self::assertSame($name.'::view', $result[0]->getControllerName());
        }
    }

    public function testAnonymousFunctionsAndInvokeMethodsDoNotShareEntries()
    {
        $factory = new ArgumentMetadataFactory();
        $first = static fn (int $a) => null;
        $second = static fn (string $b) => null;
        foreach ([[$first, 'a'], [$second, 'b'], [$first, 'a']] as [$function, $name]) {
            $invoke = [$function, '__invoke'];
            self::assertSame($name, $factory->createArgumentMetadata($function)[0]->getName());
            self::assertSame($name, $factory->createArgumentMetadata($invoke, new ReflectionMethod(...$invoke))[0]->getName());
        }
    }

    public function testWarmEntriesRecreateObjectsAndCloneAttributesInOrder()
    {
        $controller = new FactoryChildController();
        $factory = new ArgumentMetadataFactory();
        $first = $factory->createArgumentMetadata([$controller, 'withObjects']);
        FactoryTraceAttribute::$events = [];
        $second = (new ArgumentMetadataFactory())->createArgumentMetadata($controller->withObjects(...));
        self::assertSame(['clone', 'default'], FactoryTraceAttribute::$events);
        self::assertEquals($first, $second);
        self::assertNotSame($first[0], $second[0]);
        self::assertNotSame($first[0]->getAttributes()[0], $second[0]->getAttributes()[0]);
        self::assertNotSame($first[1]->getDefaultValue(), $second[1]->getDefaultValue());
    }

    public function testCustomReflectorStillGetsItsParameterLookups()
    {
        $action = static fn (string $label) => null;
        $reflector = new class($action) extends ReflectionFunction {
            public int $calls = 0;

            public function getParameters(): array
            {
                ++$this->calls;

                return parent::getParameters();
            }
        };
        $factory = new ArgumentMetadataFactory();
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame('label', $factory->createArgumentMetadata('strlen', $reflector)[0]->getName());
        }
        self::assertSame(2, $reflector->calls);
    }

    public function testMutatingAnArgumentCannotChangeTheNextResult()
    {
        $controller = new FactoryChildController();
        $factory = new ArgumentMetadataFactory();
        $arguments = $factory->createArgumentMetadata($controller);
        $property = new ReflectionProperty(ArgumentMetadata::class, 'name');
        $property->setValue($arguments[0], 'changed');
        self::assertSame('changed', $arguments[0]->getName());
        self::assertSame('id', $factory->createArgumentMetadata($controller)[0]->getName());
    }

    public function testPlainSignaturesDoNotKeepTheReceiverAlive()
    {
        $factory = new ArgumentMetadataFactory();
        $controller = new FactoryChildController();
        $ref = WeakReference::create($controller);
        $a = $factory->createArgumentMetadata($controller);
        $b = $factory->createArgumentMetadata($controller);
        unset($controller);
        gc_collect_cycles();
        self::assertNull($ref->get());
        self::assertNotSame($a[0], $b[0]);
    }
}

class FactoryParentController
{
    public function view(self $receiver, ?string ...$filters): void
    {
    }
}

final class FactoryChildController extends FactoryParentController
{
    public function __invoke(int $id): void
    {
    }

    public function withObjects(#[FactoryTraceAttribute] string $key, FactoryTraceDefault $settings = new FactoryTraceDefault()): void
    {
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class FactoryTraceAttribute
{
    public static array $events = [];

    public function __clone()
    {
        self::$events[] = 'clone';
    }
}

final class FactoryTraceDefault
{
    public function __construct()
    {
        FactoryTraceAttribute::$events[] = 'default';
    }
}
