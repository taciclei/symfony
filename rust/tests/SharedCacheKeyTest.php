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
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class SharedCacheKeyTest extends TestCase
{
    /**
     * PHP remembers the attributes of the groups under the key of the
     * application. The calls without this key must not see them.
     */
    #[DataProvider('provideContexts')]
    public function testAKeyOfTheApplicationOnlyChangesItsOwnCalls(array $context): void
    {
        $serializer = new Serializer([new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()))], [new JsonEncoder()]);
        $value = new SharedKeyValue();
        $serializer->normalize($value, 'json', $context + ['cache_key' => 'key', 'groups' => ['short']]);
        $serializer->normalize($value, 'json', ['cache_key' => 'key']);
        self::assertSame(['id' => 1, 'name' => 'name'], $serializer->normalize($value, 'json'));
        self::assertSame([['id' => 1, 'name' => 'name']], $serializer->normalize([$value], 'json'));
        self::assertSame('{"id":1,"name":"name"}', $serializer->serialize($value, 'json'));
        self::assertSame(['id' => 1], $serializer->normalize($value, 'json', ['groups' => ['short']]));
    }

    public static function provideContexts(): iterable
    {
        yield 'a plan' => [[]];
        yield 'PHP' => [['callbacks' => ['id' => static fn ($value) => $value]]];
    }
}

final class SharedKeyValue
{
    #[Groups('short')]
    public int $id = 1;
    public string $name = 'name';
}
