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
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class ChangingNormalizerTest extends TestCase
{
    public function testArraysStartAtTheirFirstItem()
    {
        $serializer = new Serializer([new ChangingNormalizer()]);
        $data = new ChangingItem();
        end($data->list);
        for ($i = 0; $i < 3; ++$i) {
            $result = $serializer->normalize($data);
            self::assertSame(['list' => [1, 2, 3], 'value' => 'a'], $result);
            self::assertSame(1, current($result['list']));
        }
        self::assertSame(3, current($data->list));
    }

    public function testCallbacksCanChangeDuringTheReading()
    {
        for ($i = 0; $i < 2; ++$i) {
            $normalizer = new ChangingNormalizer();
            $normalizer->reading = static fn () => ['callbacks' => ['value' => static fn ($value) => strtoupper($value)]];
            $serializer = new Serializer([$normalizer]);
            self::assertSame(['list' => [1, 2, 3], 'value' => 'A'], $serializer->normalize(new ChangingItem()));
            self::assertSame(['list' => [1, 2, 3], 'value' => 'A'], $serializer->normalize(new ChangingItem()));
        }
    }

    public function testTheContextOfTheChildComesBeforeTheSerializer()
    {
        $normalizer = new ChangingContextNormalizer();
        $serializer = new Serializer([$normalizer]);
        $data = new ChangingItem();
        $data->value = [new ChangingItem()];
        $serializer->normalize($data);
        $normalizer->next = new class extends Serializer {
            public function normalize(mixed $data, ?string $format = null, array $context = []): string
            {
                return 'next';
            }
        };
        self::assertSame(['list' => 'next', 'value' => 'next'], $serializer->normalize($data));
    }
}

class ChangingItem
{
    public array $list = [1, 2, 3];
    public mixed $value = 'a';
}

class ChangingNormalizer extends AbstractObjectNormalizer
{
    public ?Closure $reading = null;

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => true];
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return ['list', 'value'];
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
        if ($this->reading) {
            $this->defaultContext = ($this->reading)() + $this->defaultContext;
        }

        return $object->$attribute;
    }

    protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void
    {
    }
}

class ChangingContextNormalizer extends ChangingNormalizer
{
    public ?Serializer $next = null;

    protected function createChildContext(array $parentContext, string $attribute, ?string $format): array
    {
        if ($this->next) {
            $this->setSerializer($this->next);
        }

        return parent::createChildContext($parentContext, $attribute, $format);
    }
}
