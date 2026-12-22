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
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\RegisterServiceSubscribersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Contracts\Service\Attribute\SubscribedService;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

final class SubscriberRegistrationTest extends TestCase
{
    private const TAG = 'container.service_subscriber';

    public function testOptionalTypesKeepKeysAndFirstTagWins()
    {
        $builder = new ContainerBuilder();
        $root = $builder->register('root', RegistrationFixture::class)
            ->addTag(self::TAG)
            ->addTag(self::TAG, ['key' => 'explicit', 'id' => 'first'])
            ->addTag(self::TAG, ['key' => 'explicit', 'id' => 'second']);
        RegistrationFixture::$entries = [
            8 => '?Reader\A|Writer\B',
            'explicit' => 'A&B',
            new SubscribedService('other', 'App\Item', nullable: true),
        ];
        (new RegisterServiceSubscribersPass())->process($builder);

        $map = self::services($builder, $root);
        self::assertSame(['Reader\A|Writer\B', 'explicit', 'other'], array_keys($map));
        self::assertEquals(new TypedReference('Reader\A|Writer\B', 'Reader\A|Writer\B', 3), $map['Reader\A|Writer\B']);
        self::assertEquals(new TypedReference('first', 'A&B'), $map['explicit']);
        self::assertEquals(new TypedReference('App\Item', 'App\Item', 3, 'other'), $map['other']);
    }

    public function testNamedServicesAreLookedUpAfterTheSubscriberCallback()
    {
        $builder = new ContainerBuilder();
        $class = new class implements ServiceSubscriberInterface {
            public static ?ContainerBuilder $builder;

            public static function getSubscribedServices(): array
            {
                self::$builder->setAlias('Product $displayName', 'catalog');

                return ['display.name' => 'Product', 'Controller::getSKU' => 'Product', 'Other::list' => 'Product'];
            }
        };
        $class::$builder = $builder;
        $root = $builder->register('consumer', $class::class)->addTag(self::TAG);

        (new RegisterServiceSubscribersPass())->process($builder);

        $class::$builder = null;
        $map = self::services($builder, $root);
        self::assertSame('displayName', $map['display.name']->getName());
        self::assertSame('sKU', $map['Controller::getSKU']->getName());
        self::assertNull($map['Other::list']->getName());
    }

    public function testNestedSubscribersUseTheOwningId()
    {
        RegistrationFixture::$entries = ['reader' => 'Reader'];
        $builder = new ContainerBuilder();
        $inner = (new Definition(RegistrationFixture::class))->addTag(self::TAG);
        $builder->register('007')->setProperties(['nested' => new IteratorArgument([[$inner]])]);
        $builder->register('skipped', RegistrationFixture::class)->addTag(self::TAG)->addTag('container.excluded');

        $pass = new RegisterServiceSubscribersPass();
        $pass->process($builder);

        self::assertSame('Reader', (string) self::services($builder, $inner)['reader']);
        $id = $inner->getTag('container.service_subscriber.locator')[0]['id'];
        self::assertSame('007', $builder->getDefinition($id)->getArgument(0));
        self::assertFalse($builder->getDefinition('skipped')->hasTag('container.service_subscriber.locator'));
        self::assertSame('007', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testInvalidTypesFailAtTheOriginalKeyAndThePassCanBeReused()
    {
        $pass = new RegisterServiceSubscribersPass();
        foreach (['A|B&C', '??A', '1Wrong', 'A\\', 'A||B', 'A&?B', 'A $name', "A\0"] as $type) {
            $builder = new ContainerBuilder();
            $root = $builder->register('reader', RegistrationFixture::class)->addTag(self::TAG);
            RegistrationFixture::$entries = ['Reader', 'invalid' => $type];
            try {
                $pass->process($builder);
                self::fail('Invalid subscriber type accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('service "reader" key "invalid"', $error->getMessage());
            }
            self::assertNull((new ReflectionProperty($pass, 'container'))->getValue($pass));
            self::assertFalse($root->hasTag('container.service_subscriber.locator'));
        }
    }

    public function testBinaryAndLineEndingCases()
    {
        RegistrationFixture::$entries = ["?\x7fA\\\xff9", "Tail\n"];
        $builder = new ContainerBuilder();
        $root = $builder->register('reader', RegistrationFixture::class)->addTag(self::TAG);

        (new RegisterServiceSubscribersPass())->process($builder);

        $map = self::services($builder, $root);
        self::assertSame(["\x7fA\\\xff9", "Tail\n"], array_keys($map));
        self::assertSame(3, $map["\x7fA\\\xff9"]->getInvalidBehavior());
    }

    public function testPlainRootsPreserveTheLastIdAndCustomDefinitions()
    {
        $builder = new ContainerBuilder();
        $pass = new RegisterServiceSubscribersPass();
        $builder->register('25')->setArguments([new Reference('other')]);
        $builder->register('ignored')->addTag('container.excluded');
        $pass->process($builder);
        self::assertSame('25', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));

        $custom = new class extends Definition {
            public int $calls = 0;

            public function setArguments(array $arguments): static
            {
                ++$this->calls;

                return parent::setArguments($arguments);
            }
        };
        $builder->setDefinition('other', $custom);
        $pass->process($builder);
        self::assertSame(1, $custom->calls);
        self::assertSame('other', (new ReflectionProperty($pass, 'currentId'))->getValue($pass));
    }

    public function testNestedSubscriberUnderAnActiveSubscriber()
    {
        RegistrationFixture::$entries = ['Reader'];
        $builder = new ContainerBuilder();
        $child = (new Definition(RegistrationFixture::class))->addTag(self::TAG);
        $outer = $builder->register('outer', RegistrationFixture::class)->addTag(self::TAG)->addMethodCall('set', [$child]);

        (new RegisterServiceSubscribersPass())->process($builder);

        self::assertTrue($outer->hasTag('container.service_subscriber.locator'));
        self::assertTrue($child->hasTag('container.service_subscriber.locator'));
    }

    private static function services(ContainerBuilder $builder, Definition $root): array
    {
        $id = $root->getTag('container.service_subscriber.locator')[0]['id'];
        $prototype = $builder->getDefinition($id)->getFactory()[0];

        return array_map(static fn ($entry) => $entry->getValues()[0], $builder->getDefinition((string) $prototype)->getArgument(0));
    }
}

final class RegistrationFixture implements ServiceSubscriberInterface
{
    public static array $entries;

    public static function getSubscribedServices(): array
    {
        return self::$entries;
    }
}
