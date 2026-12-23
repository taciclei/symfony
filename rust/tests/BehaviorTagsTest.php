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
use Symfony\Component\DependencyInjection\Compiler\AddBehaviorDescribingTagsPass;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class BehaviorTagsTest extends TestCase
{
    private const PARAMETER = 'container.behavior_describing_tags';

    public function testBundleDefaultsLeaveHolesUntilTheNextPass()
    {
        $container = new ContainerBuilder();
        $pass = new AddBehaviorDescribingTagsPass(['proxy', 'kernel.reset', 'kernel.reset', 'kernel.event_listener', 'proxy']);
        $pass->process($container);
        $first = $container->getParameter(self::PARAMETER);
        $this->assertSame([0, 1, 2, 3, 4, 5, 7, 9], array_keys($first));
        $this->assertSame('kernel.reset', $first[7]);
        $this->assertSame('kernel.event_listener', $first[9]);

        $first[] = 'another';
        $this->assertSame(10, array_key_last($first));
        $pass->process($container);
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 7], array_keys($container->getParameter(self::PARAMETER)));
    }

    public function testEmptyAndSingleTagMergesKeepThePhpAppendOffsetAndCursor()
    {
        $container = new ContainerBuilder();
        $empty = ['removed'];
        unset($empty[0]);
        $single = ['keep', 'removed'];
        unset($single[1]);
        next($single);
        foreach ([[[], $empty], [$empty, []], [$single, []], [[], $single]] as [$existing, $added]) {
            $expected = array_unique(array_merge($existing, $added));
            $container->setParameter(self::PARAMETER, $existing);
            (new AddBehaviorDescribingTagsPass($added))->process($container);
            $actual = $container->getParameter(self::PARAMETER);
            $this->assertSame(key($expected), key($actual));
            $actual[] = $expected[] = 'after';
            $this->assertSame($expected, $actual);
        }
    }

    public function testDeletedAndNegativeKeysCountOnlyLiveEntries()
    {
        $container = new ContainerBuilder();
        $existing = [4 => 'reset', 5 => 'deleted', 9 => 'reset', -2 => 'proxy'];
        unset($existing[5]);
        $container->setParameter(self::PARAMETER, $existing);
        (new AddBehaviorDescribingTagsPass([8 => 'proxy', 3 => 'custom']))->process($container);

        $this->assertSame([0 => 'reset', 2 => 'proxy', 4 => 'custom'], $container->getParameter(self::PARAMETER));
    }

    public function testBinaryAndNumericLookingStringsRetainTheirBytes()
    {
        $container = new ContainerBuilder();
        $container->setParameter(self::PARAMETER, ["a\0b", '0', '', '01', "\xff"]);
        (new AddBehaviorDescribingTagsPass(["a\0b", '1', '-0', '01', "\0", "\xff", 'A']))->process($container);

        $this->assertSame(["a\0b", '0', '', '01', "\xff", 6 => '1', '-0', 9 => "\0", 11 => 'A'], $container->getParameter(self::PARAMETER));
    }

    public function testStringKeysAreReplacedBeforeComparingTheValues()
    {
        $container = new ContainerBuilder();
        $container->setParameter(self::PARAMETER, ['rule' => 'old', 'new', 'old', '01' => 'inner']);
        (new AddBehaviorDescribingTagsPass(['rule' => 'new', '01' => 'extra', 'outer']))->process($container);

        $this->assertSame(['rule' => 'new', 1 => 'old', '01' => 'extra', 2 => 'outer'], $container->getParameter(self::PARAMETER));
    }

    public function testAWinningReferenceKeepsItsIdentity()
    {
        $container = new ContainerBuilder();
        $name = 'custom';
        $container->setParameter(self::PARAMETER, ['proxy']);
        $pass = new AddBehaviorDescribingTagsPass([&$name, 'custom']);
        $pass->process($container);
        $name = 'changed';
        $this->assertSame(['proxy', 'changed'], $container->getParameter(self::PARAMETER));

        $pass->process($container);
        $this->assertSame(['proxy', 'changed', 3 => 'custom'], $container->getParameter(self::PARAMETER));
    }

    public function testConversionsAndScalarComparisonsKeepTheOriginalValues()
    {
        $name = new class implements Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return 'proxy';
            }
        };
        $container = new ContainerBuilder();
        $container->setParameter(self::PARAMETER, [false, true, 0, $name]);
        (new AddBehaviorDescribingTagsPass(['', '1', '0', 'proxy', 'last']))->process($container);

        $this->assertSame([false, true, 0, $name, 8 => 'last'], $container->getParameter(self::PARAMETER));
        $this->assertSame(1, $name->calls);
    }

    public function testDecoratorRetainsBehaviorTagsOnTheInnerService()
    {
        $container = new ContainerBuilder();
        $container->register('repository')->addTag('kernel.reset', ['method' => 'clear'])->addTag('role');
        $container->register('decorator')->setDecoratedService('repository');
        (new AddBehaviorDescribingTagsPass(['proxy', 'kernel.reset']))->process($container);
        (new DecoratorServicePass())->process($container);

        $this->assertSame(['kernel.reset' => [['method' => 'clear']]], $container->getDefinition('decorator.inner')->getTags());
        $this->assertFalse($container->getDefinition('decorator')->hasTag('kernel.reset'));
        $this->assertTrue($container->getDefinition('decorator')->hasTag('role'));
    }

    public function testConditionalTagsAreAppliedBeforeRemovingTheParameter()
    {
        $container = new ContainerBuilder();
        $container->register('original', stdClass::class);
        $container->register('outer', ArrayObject::class)->setDecoratedService('original')
            ->setInstanceofConditionals([Countable::class => (new ChildDefinition(''))->addTag('custom')->addTag('role')]);
        (new AddBehaviorDescribingTagsPass(['proxy', 'custom']))->process($container);

        (new ResolveInstanceofConditionalsPass())->process($container);

        $this->assertTrue($container->getDefinition('outer')->hasTag('custom'));
        $this->assertFalse($container->getDefinition('outer')->hasTag('role'));
        $this->assertFalse($container->hasParameter(self::PARAMETER));
    }
}
