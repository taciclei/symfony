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
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class SerializerContextTest extends TestCase
{
    public function testDefaultContextSkipsNullValues()
    {
        $serializer = self::serializer(['skip_null_values' => true]);
        $data = new ContextNode();
        $data->next = new ContextNode();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['id' => 1, 'next' => ['id' => 1]], $serializer->normalize($data));
            self::assertSame([['id' => 1], ['id' => 1]], $serializer->normalize([new ContextNode(), new ContextNode()]));
            self::assertSame(['id' => 1, 'next' => null], $serializer->normalize(new ContextNode(), null, ['skip_null_values' => false]));
            self::assertSame(1, $serializer->denormalize(['id' => 1, 'next' => null], ContextNode::class)->id);
        }
    }

    public function testDefaultCircularReferenceHandlerReceivesTheContext()
    {
        $calls = [];
        $serializer = self::serializer(['circular_reference_handler' => static function (object $object, ?string $format, array $context) use (&$calls) {
            $calls[] = [$object->id, $format, array_keys($context), $context['circular_reference_limit_counters']];

            return 'seen';
        }]);
        $data = new ContextNode();
        $data->next = new ContextNode();
        $data->next->id = 2;
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['id' => 1, 'next' => ['id' => 2, 'next' => null]], $serializer->normalize($data, 'json'));
        }
        self::assertSame([], $calls);
        $data->next->next = $data;
        self::assertSame(['id' => 1, 'next' => ['id' => 2, 'next' => 'seen']], $serializer->normalize($data, 'json'));
        self::assertSame([[1, 'json', ['_read_attributes', 'cache_key', 'circular_reference_limit_counters'], [spl_object_id($data->next) => 1]]], $calls);
    }

    private static function serializer(array $defaultContext): Serializer
    {
        return new Serializer([new ObjectNormalizer(defaultContext: $defaultContext)], [], $defaultContext);
    }
}

class ContextNode
{
    public int $id = 1;
    public ?self $next = null;
}
