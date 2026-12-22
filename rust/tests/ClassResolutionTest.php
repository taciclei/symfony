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
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;

final class ClassResolutionTest extends TestCase
{
    public function testAssignedClassIsComparedToNull()
    {
        $container = new ContainerBuilder();
        $empty = $container->register('Missing\EmptyClass')->setClass('');
        $zero = $container->register('Missing\ZeroClass')->setClass('0');
        $synthetic = $container->register('Missing\Synthetic')->setSynthetic(true);
        $invalid = $container->register('Missing\Invalid')->addError(static fn () => throw new LogicException('Deferred error was evaluated.'));
        $ordinary = $container->register(Definition::class)->setAbstract(true);
        (new ResolveClassPass())->process($container);

        self::assertSame('', $empty->getClass());
        self::assertSame('0', $zero->getClass());
        self::assertNull($synthetic->getClass());
        self::assertNull($invalid->getClass());
        self::assertSame(Definition::class, $ordinary->getClass());
        self::assertTrue($ordinary->getChanges()['class']);
    }

    public function testAutoloadCanChangeLaterDefinitions()
    {
        $container = new ContainerBuilder();
        $name = 'ClassResolutionProbe\TriggersAutoload';
        $first = $container->register($name);
        $second = $container->register('Missing\Later');
        $last = $container->register(Definition::class)->setClass('placeholder');
        $loader = static function (string $class) use ($name, $second, $last): void {
            if ($name === $class) {
                $second->setClass('explicit');
                $last->setClass(null);
                class_alias(Definition::class, $class);
            }
        };
        spl_autoload_register($loader, true, true);
        try {
            (new ResolveClassPass())->process($container);
        } finally {
            spl_autoload_unregister($loader);
        }

        self::assertSame($name, $first->getClass());
        self::assertSame('explicit', $second->getClass());
        self::assertSame(Definition::class, $last->getClass());
    }

    public function testSharedDefinitionIsCheckedAgainUnderItsNextName()
    {
        $container = new ContainerBuilder();
        $definition = $container->register('app.service');
        $container->setDefinition(Definition::class, $definition);
        $container->setDefinition('Missing\AnotherName', $definition);
        $pass = new ResolveClassPass();
        $pass->process($container);
        self::assertSame(Definition::class, $definition->getClass());

        $definition->setClass(null);
        $pass->process($container);
        self::assertSame(Definition::class, $definition->getClass());
    }

    public function testCustomGettersAreCalledInOrder()
    {
        $container = new ContainerBuilder();
        $definition = new class extends Definition {
            public array $calls = [];

            public function isSynthetic(): bool
            {
                $this->calls[] = 'synthetic';

                return parent::isSynthetic();
            }

            public function hasErrors(): bool
            {
                $this->calls[] = 'errors';

                return parent::hasErrors();
            }

            public function getClass(): ?string
            {
                $this->calls[] = 'class';

                return parent::getClass();
            }

            public function setClass(?string $class): static
            {
                $this->calls[] = $class;

                return parent::setClass($class);
            }
        };
        $container->setDefinition(Definition::class, $definition);
        $definition->calls = [];
        $pass = new ResolveClassPass();
        $pass->process($container);
        $definition->addError('invalid');
        $pass->process($container);
        $definition->setSynthetic(true);
        $pass->process($container);

        self::assertSame(['synthetic', 'errors', 'class', Definition::class, 'synthetic', 'errors', 'synthetic'], $definition->calls);
    }

    public function testAssignedSyntheticChildStillReportsTheParentCycle()
    {
        $container = new ContainerBuilder();
        $container->setDefinition('left', (new ChildDefinition('right'))->setClass('left')->setSynthetic(true));
        $container->setDefinition('right', (new ChildDefinition('left'))->addError('deferred'));

        $this->expectException(ServiceCircularReferenceException::class);
        $this->expectExceptionMessage('right -> left -> right');
        (new ResolveClassPass())->process($container);
    }

    public function testLazyDefinitionIsInitializedOnlyInSourceOrder()
    {
        $container = new ContainerBuilder();
        $first = $container->register(Definition::class);
        $ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function (Definition $definition) use ($first): void {
            self::assertSame(Definition::class, $first->getClass());
            $definition->setSynthetic(true);
        });
        $container->setDefinition('Missing\Lazy', $ghost);
        (new ResolveClassPass())->process($container);
        self::assertTrue($ghost->isSynthetic());
        self::assertNull($ghost->getClass());
    }

    public function testBinaryIdentifiersAndTrailingLineFeed()
    {
        $container = new class extends ContainerBuilder {
            public function getDefinitions(): array
            {
                return [
                    "A\0\\B" => new Definition(),
                    "A\\\0" => new Definition(),
                    'A\1' => new Definition(),
                    'A\\' => new Definition(),
                    '\A\B' => new Definition(),
                    "A\\\x7f\xff\n" => new Definition(),
                ];
            }
        };
        $id = "A\\\x7f\xff\n";

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Service id "'.$id.'" looks like a FQCN');
        (new ResolveClassPass())->process($container);
    }

    public function testPcreErrorStateChangesOnlyWhenTheNameIsTested()
    {
        $container = new ContainerBuilder();
        $definition = $container->register('app.service')->setSynthetic(true);
        $pass = new ResolveClassPass();
        preg_match('//u', "\xff");
        $pass->process($container);
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        $definition->setSynthetic(false);
        $pass->process($container);
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }
}
