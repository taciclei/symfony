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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class ConstructorKeysTest extends TestCase
{
    public function testResolutionPrecedesLastDollarAndDuplicateFolding()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('name', 'first');
        $builder->register('original', stdClass::class);
        $builder->register('item', ConstructorKeyItem::class)
            ->setShared(false)
            ->setArguments([
                'string $%name%' => 'before',
                '$second' => new Reference('original'),
                'literal$ignored$first' => 'after',
                'plain' => 123,
                'end$' => null,
            ]);

        $expected = ['first' => 'after', 'second' => $builder->get('original'), 'plain' => 123, '' => null];
        self::assertSame($expected, $builder->get('item')->values);
        self::assertSame($expected, $builder->get('item')->values);
    }

    public function testFactoryReceivesPositionalArgumentsThenExactByteKeys()
    {
        $builder = new ContainerBuilder();
        $builder->register('item', ConstructorKeyItem::class)
            ->setFactory([ConstructorKeyItem::class, 'make'])
            ->setShared(false)
            ->setArguments([
                -8 => 1,
                '$-8' => 2,
                'int $0' => 3,
                '$01' => 4,
                '$-0' => 5,
                "a\0b\$c\0d" => 6,
                "one\$two\nthree\$four" => 7,
                "a\xFF\$b\xFE" => 8,
            ]);

        $expected = [2, 3, '01' => 4, '-0' => 5, "c\0d" => 6, "two\nthree\$four" => 7, "b\xFE" => 8];
        self::assertSame($expected, $builder->get('item')->values);
        self::assertSame($expected, $builder->get('item')->values);
    }

    public function testCompiledAndUncompiledDefaultsAgree()
    {
        $builder = new ContainerBuilder();
        $builder->register('pair', ConstructorKeyPair::class)
            ->setPublic(true)
            ->setShared(false)
            ->setArguments(['$second' => 'chosen']);
        self::assertSame(['default', 'chosen'], $builder->get('pair')->values);
        $builder->compile();
        self::assertSame(['default', 'chosen'], $builder->get('pair')->values);
    }

    public function testUnknownArgumentDoesNotPoisonSharedService()
    {
        $builder = new ContainerBuilder();
        $definition = $builder->register('pair', ConstructorKeyPair::class)
            ->setArguments(['string $unknown' => 2]);
        try {
            $builder->get('pair');
            self::fail('Expected a named argument error.');
        } catch (Error $e) {
            self::assertSame('Unknown named parameter $unknown', $e->getMessage());
        }

        self::assertFalse($builder->initialized('pair'));
        $definition->setArguments(['string $first' => 'recovered']);
        self::assertSame(['recovered', 'fallback'], $builder->get('pair')->values);
    }

    public function testPositionalAfterNamedKeepsTheEngineError()
    {
        $builder = new ContainerBuilder();
        $builder->register('item', ConstructorKeyItem::class)
            ->setFactory([ConstructorKeyItem::class, 'make'])
            ->setArguments(['$name' => 1, '$9' => 2]);

        $this->expectException(Error::class);
        $this->expectExceptionMessage('Cannot use positional argument after named argument');
        $builder->get('item');
    }

    public function testOverwrittenServiceReferenceStillResolves()
    {
        $builder = new ContainerBuilder();
        $builder->register('item', ConstructorKeyItem::class)
            ->setArguments(['$name' => new Reference('missing'), 'type $name' => 'last']);

        $this->expectException(Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException::class);
        $builder->get('item');
    }
}

final class ConstructorKeyItem
{
    public array $values;

    public function __construct(...$values)
    {
        $this->values = $values;
    }

    public static function make(...$values): self
    {
        return new self(...$values);
    }
}

final class ConstructorKeyPair
{
    public array $values;

    public function __construct(string $first = 'default', string $second = 'fallback')
    {
        $this->values = [$first, $second];
    }
}
