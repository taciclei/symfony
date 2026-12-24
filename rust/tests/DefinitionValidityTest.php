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
use Symfony\Component\DependencyInjection\Compiler\CheckDefinitionValidityPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

final class DefinitionValidityTest extends TestCase
{
    public function testErrorDoesNotTriggerLazyMessageOrPublicName()
    {
        $container = new DefinitionValidityContainer();
        $container->register('ignore')->setSynthetic(true)->setPublic(true)->addError(static function () {
            throw new LogicException('Deferred error evaluated');
        })->addTag('invalid', ['not.scalar' => new stdClass()]);
        $container->register('visible', stdClass::class)->setPublic(true);
        $container->setAlias('alias', 'visible')->setPublic(true);
        (new CheckDefinitionValidityPass())->process($container);
        $this->assertSame(['visible', 'alias'], $container->names);
    }

    public function testLiveChangesDuringPublicNameResolutionAreValidated()
    {
        $container = new DefinitionValidityContainer();
        $container->register('change', stdClass::class)->setPublic(true);
        $container->register('later', stdClass::class);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A "tags" attribute must be of a scalar-type for service "later", tag "added", attribute "nested.1".');
        (new CheckDefinitionValidityPass())->process($container);
    }

    public function testLocatorCanLoseItsTagBetweenPasses()
    {
        $container = new ContainerBuilder();
        $service = $container->register('client', '0')->addTag('container.service_locator');
        $pass = new CheckDefinitionValidityPass();
        $pass->process($container);
        $service->clearTag('container.service_locator');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The definition for "client" has no class.');
        $pass->process($container);
    }

    public function testRepeatedTagValidationRetainsReferences()
    {
        $container = new ContainerBuilder();
        $value = null;
        $container->register('active', stdClass::class)->addTag('event', ['item' => &$value]);
        $pass = new CheckDefinitionValidityPass();
        $pass->process($container);
        $value = new stdClass();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tag "event", attribute "item".');
        $pass->process($container);
    }

    public function testCustomAccessorsAndFirstFailureOrder()
    {
        $container = new ContainerBuilder();
        $custom = new class extends Definition {
            public array $calls = [];

            public function hasErrors(): bool
            {
                $this->calls[] = 'errors';

                return false;
            }

            public function getClass(): ?string
            {
                $this->calls[] = 'class';

                return stdClass::class;
            }

            public function getTags(): array
            {
                $this->calls[] = 'tags';

                return ['first' => [['broken' => new stdClass()]]];
            }

            public function isPublic(): bool
            {
                throw new LogicException('Unexpected public name check');
            }
        };
        $container->setDefinition('custom', $custom);
        try {
            (new CheckDefinitionValidityPass())->process($container);
            $this->fail('An object in a tag must raise a validation error.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tag "first", attribute "broken"', $e->getMessage());
        }
        $this->assertSame(['errors', 'class', 'tags'], $custom->calls);
    }

    public function testDeepMapsAndSparseAttributes()
    {
        $container = new ContainerBuilder();
        $attributes = [3 => false, 7 => ['ok' => [1, null, 2.5]]];
        $invalid = new stdClass();
        for ($i = 0; $i < 40; ++$i) {
            $attributes = ['child' => $attributes];
            $invalid = ['child' => $invalid];
        }
        $service = $container->register('deep', stdClass::class)->addTag('valid', $attributes);
        $pass = new CheckDefinitionValidityPass();
        $pass->process($container);
        $this->assertSame([$attributes], $service->getTag('valid'));
        $service->addTag('second', $invalid);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tag "second", attribute "'.str_repeat('child.', 39).'child".');
        $pass->process($container);
    }
}

final class DefinitionValidityContainer extends ContainerBuilder
{
    public array $names = [];

    public function resolveEnvPlaceholders(mixed $value, string|bool|null $format = null, ?array &$usedEnvs = null): mixed
    {
        if ('service_container' !== $value) {
            $this->names[] = $value;
        }
        if ('change' === $value) {
            $this->getDefinition('later')->addTag('added', ['nested' => [true, new stdClass()]]);
        }

        return parent::resolveEnvPlaceholders($value, $format, $usedEnvs);
    }
}
