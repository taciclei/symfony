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
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class NormalizerQuestionsTest extends TestCase
{
    public function testEmptyArraysOfAListAreAskedOnce()
    {
        $asked = new QuestionedNormalizer();
        $serializer = new Serializer([$asked, new ObjectNormalizer()]);
        for ($i = 0; $i < 2; ++$i) {
            $asked->values = [];
            self::assertEquals([new ArrayObject(), 1, [2, new ArrayObject()]], $serializer->normalize([[], 1, [2, []]], null, ['empty_array_as_object' => true]));
            self::assertSame([[], 1, [2, []], 2, []], array_slice($asked->values, 1));
        }
    }

    public function testUnsupportedObjectsOfAListAreAskedOnce()
    {
        $asked = new QuestionedNormalizer();
        $serializer = new Serializer([$asked]);
        for ($i = 0; $i < 2; ++$i) {
            $asked->values = [];
            try {
                $serializer->normalize([1, new UnsupportedItem()]);
                self::fail('No normalizer supports this object.');
            } catch (NotNormalizableValueException $e) {
                self::assertSame('Could not normalize object of type "UnsupportedItem", no supporting normalizer found.', $e->getMessage());
            }
            self::assertSame([1, 'UnsupportedItem'], array_slice($asked->values, 1));
        }
    }

    public function testDeepArraysAreAskedOnce()
    {
        $asked = new QuestionedNormalizer();
        $serializer = new Serializer([$asked]);
        $data = 'end';
        for ($i = 0; $i < 70; ++$i) {
            $data = [$data, $i];
        }
        for ($i = 0; $i < 2; ++$i) {
            $asked->values = [];
            self::assertSame($data, $serializer->normalize($data));
            self::assertCount(141, $asked->values);
        }
    }
}

class UnsupportedItem
{
}

class QuestionedNormalizer implements NormalizerInterface
{
    public array $values = [];

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        $this->values[] = is_object($data) ? $data::class : $data;

        return false;
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): string
    {
        throw new LogicException();
    }
}
