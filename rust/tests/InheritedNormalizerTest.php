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
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;

final class InheritedNormalizerTest extends TestCase
{
    public function testNamesGroupsAndNestedObjects()
    {
        $serializer = self::serializer(InheritingNormalizer::class);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['renamed' => 1, 'two_words' => [1, ['k' => null]], 'next' => ['renamed' => 1, 'two_words' => [], 'next' => null]], $serializer->normalize(new InheritedItem(new InheritedItem(words: [])), 'json', ['groups' => ['a', 'b']]));
            self::assertSame(['renamed' => 1], $serializer->normalize(new InheritedItem(), 'json', ['groups' => 'a', 'skip_null_values' => true]));
            self::assertSame(['renamed' => 1, 'two_words' => [1, ['k' => null]]], $serializer->normalize(new InheritedItem(), null, ['skip_null_values' => true]));
        }
    }

    public function testCallbacksAndAttributeListsStillApply()
    {
        $serializer = self::serializer(InheritingNormalizer::class);
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(['renamed' => 2, 'two_words' => [], 'next' => null], $serializer->normalize(new InheritedItem(words: []), null, ['callbacks' => ['id' => static fn ($value) => $value + 1]]));
            self::assertSame(['next' => ['renamed' => 1]], $serializer->normalize(new InheritedItem(new InheritedItem()), null, ['attributes' => ['next' => ['id']]]));
        }
    }

    public function testOverriddenMethodsAreCalledOnce()
    {
        $serializer = self::serializer(OverridingNormalizer::class);
        for ($i = 0; $i < 2; ++$i) {
            OverridingNormalizer::$calls = [];
            self::assertSame(['renamed' => 1, 'two_words' => [], 'next' => null], $serializer->normalize(new InheritedItem(words: []), 'json'));
            self::assertSame(['read id', 'read twoWords', 'read next', 'context id', 'context twoWords', 'context next'], OverridingNormalizer::$calls);
        }
    }

    public function testNormalizersOfScalarsAreAskedOnceWithTheirContext()
    {
        $asked = new AskedNormalizer();
        $serializer = self::serializer(InheritingNormalizer::class, $asked);
        for ($i = 0; $i < 2; ++$i) {
            $asked->calls = [];
            self::assertSame(['renamed' => 1, 'two_words' => [], 'next' => null], $serializer->normalize(new InheritedItem(words: []), 'json', ['cache_key' => 'root']));
            self::assertSame([['InheritedItem', 'root'], [1, 'root-id'], [[], 'root-twoWords'], [null, 'root-next']], $asked->calls);
        }
    }

    public function testTheContextOfAnAttributeStillApplies()
    {
        $serializer = self::serializer(InheritingNormalizer::class, new AskedNormalizer(true));
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(['with' => 'own', 'without' => 'none'], $serializer->normalize(new InheritedContext()));
        }
    }

    public function testArraysForgetTheirNextKey()
    {
        $emptied = [1, 2];
        array_pop($emptied);
        array_pop($emptied);
        $serializer = self::serializer(InheritingNormalizer::class);
        for ($i = 0; $i < 2; ++$i) {
            $list = $serializer->normalize([$emptied, 1]);
            $list[0][] = 'first';
            self::assertSame([['first'], 1], $list);
            $item = $serializer->normalize(new InheritedItem(words: $emptied));
            $item['two_words'][] = 'first';
            self::assertSame(['first'], $item['two_words']);
        }
    }

    public function testTheNameConverterSeparatesGroupsAndClasses()
    {
        $converter = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()));
        $fallback = new MetadataAwareNameConverter(new ClassMetadataFactory(new AttributeLoader()), new CamelCaseToSnakeCaseNameConverter());
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame('forA', $converter->normalize('name', InheritedNames::class, null, ['groups' => ['a']]));
            self::assertSame('forB', $converter->normalize('name', InheritedNames::class, null, ['groups' => ['k' => 'b']]));
            self::assertSame('name', $converter->normalize('name', InheritedItem::class, null, ['groups' => ['a']]));
            self::assertSame('twoWords', $converter->normalize('twoWords', InheritedItem::class));
            self::assertSame('two_words', $fallback->normalize('twoWords', InheritedItem::class));
            self::assertSame('renamed', $fallback->normalize('id', InheritedItem::class, 'json', ['enable_default_groups' => true]));
        }
    }

    private static function serializer(string $class, NormalizerInterface ...$others): Serializer
    {
        $factory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([...$others, new $class($factory, new MetadataAwareNameConverter($factory, new CamelCaseToSnakeCaseNameConverter()))]);
    }
}

class InheritedItem
{
    #[Groups(['a']), SerializedName('renamed')]
    public int $id = 1;
    #[Groups(['b'])]
    public array $twoWords;
    #[Groups(['b'])]
    public ?self $next;

    public function __construct(?self $next = null, array $words = [1, ['k' => null]])
    {
        $this->next = $next;
        $this->twoWords = $words;
    }
}

class InheritedContext
{
    #[Context(['mark' => 'own'])]
    public string $with = '';
    public string $without = '';
}

class InheritedNames
{
    #[SerializedName('forA', groups: ['a']), SerializedName('forB', groups: ['b'])]
    public string $name = '';
}

class InheritingNormalizer extends AbstractObjectNormalizer
{
    public function getSupportedTypes(?string $format): array
    {
        return ['object' => true];
    }

    protected function extractAttributes(object $object, ?string $format = null, array $context = []): array
    {
        return array_values(array_filter(array_keys(get_object_vars($object)), fn ($attribute) => $this->isAllowedAttribute($object, $attribute, $format, $context)));
    }

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
        return $object->$attribute;
    }

    protected function setAttributeValue(object $object, string $attribute, mixed $value, ?string $format = null, array $context = []): void
    {
    }
}

class OverridingNormalizer extends InheritingNormalizer
{
    public static array $calls = [];

    protected function getAttributeValue(object $object, string $attribute, ?string $format = null, array $context = []): mixed
    {
        self::$calls[] = 'read '.$attribute;

        return parent::getAttributeValue($object, $attribute, $format, $context);
    }

    protected function createChildContext(array $parentContext, string $attribute, ?string $format): array
    {
        self::$calls[] = 'context '.$attribute;

        return parent::createChildContext($parentContext, $attribute, $format);
    }
}

class AskedNormalizer implements NormalizerInterface
{
    public array $calls = [];

    public function __construct(private bool $answer = false)
    {
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['*' => false];
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        $this->calls[] = [is_object($data) ? $data::class : $data, $context['cache_key'] ?? null];

        return $this->answer && is_string($data);
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): string
    {
        return $context['mark'] ?? 'none';
    }
}
