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
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;

final class KernelAnonymousArgumentsTest extends TestCase
{
    public function testVariadicOnlyClosureDoesNotHaveAnEmptySignature()
    {
        $factory = new ArgumentMetadataFactory();
        $empty = static fn () => null;
        $tail = static fn (int ...$ids) => null;
        $optional = static fn (?int $id = null) => null;
        foreach ([$empty, $empty(...)] as $controller) {
            self::assertSame([], $factory->createArgumentMetadata($controller));
            $argument = $factory->createArgumentMetadata($tail)[0];
            self::assertSame('ids', $argument->getName());
            self::assertTrue($argument->isVariadic());
            self::assertSame('int', $argument->getType());
            $argument = $factory->createArgumentMetadata($optional)[0];
            self::assertTrue($argument->hasDefaultValue());
            self::assertNull($argument->getDefaultValue());
        }
    }

    public function testAnExplicitReflectorStillDescribesTheEmptyController()
    {
        $controller = static fn () => null;
        $factory = new ArgumentMetadataFactory();
        $reflector = new ReflectionFunction(static fn (string $name) => null);
        self::assertSame([], $factory->createArgumentMetadata($controller));
        self::assertSame('name', $factory->createArgumentMetadata($controller, $reflector)[0]->getName());
        self::assertSame([], $factory->createArgumentMetadata($controller));
    }
}
