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
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

final class NormalizedListTest extends TestCase
{
    public function testGettersKeepTheirReturnTypes()
    {
        $row = ['name' => 'n', 'ratio' => 2.0, 'code' => '7', 'parent' => null, 'shadow' => 'parent', 'computed' => 'N'];
        $child = ['own' => 'child'] + $row;
        $data = [new ListedItem(), new ListedChild(), 'k' => new ListedItem(new ListedItem())];
        $serializer = self::serializer();

        // The first pass finds the properties, and the next ones read them.
        for ($i = 0; $i < 3; ++$i) {
            $result = $serializer->normalize($data);
            self::assertEquals([$row, $child, 'k' => ['parent' => $row] + $row], $result);
            self::assertSame(2.0, $result[0]['ratio']);
            self::assertSame('7', $result[1]['code']);
        }
    }

    public function testAGetterStillReportsAnInvalidValue()
    {
        $serializer = self::serializer();
        self::assertSame([['count' => 1], ['count' => 2]], $serializer->normalize([new ListedCount(1), new ListedCount('2')]));
        self::assertSame([['count' => 1], ['count' => 2]], $serializer->normalize([new ListedCount(1), new ListedCount('2')]));

        $this->expectException(TypeError::class);
        $this->expectExceptionMessage('ListedCount::getCount(): Return value must be of type int, string returned');
        $serializer->normalize([new ListedCount(1), new ListedCount('x')]);
    }

    public function testUnsetLazyAndUninitializedPropertiesUseTheGetter()
    {
        $serializer = self::serializer();
        $unset = new ListedMagic();
        $unset->clear();
        $lazy = (new ReflectionClass(ListedMagic::class))->newLazyGhost(static function () {});
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame([['value' => 'set'], ['value' => 'magic value'], ['value' => 'set']], $serializer->normalize([new ListedMagic(), $unset, $lazy]));
            self::assertSame([['id' => 1], []], $serializer->normalize([new ListedId(1), new ListedId()]));
        }
    }

    public function testDatesFollowTheOptions()
    {
        $dates = [new DateTimeImmutable('2026-01-02T03:04:05+02:00'), new DateTime('2026-01-02T03:04:05Z'), new ListedDate('2026-01-02')];
        $serializer = self::serializer();
        self::assertSame(['2026-01-02T03:04:05+02:00', '2026-01-02T03:04:05+00:00', 'custom'], $serializer->normalize($dates));
        self::assertSame(['2026', '2026', 'custom'], $serializer->normalize($dates, null, ['datetime_format' => 'Y']));
        self::assertSame([2026, 2026, 0], $serializer->normalize($dates, null, ['datetime_format' => 'Y', 'datetime_cast' => 'int']));
        self::assertSame(['01:04', '03:04', 'custom'], $serializer->normalize($dates, null, ['datetime_format' => 'H:i', 'datetime_timezone' => 'UTC']));

        $serializer = new Serializer([new DateTimeNormalizer(['datetime_format' => 'd/m/Y'])]);
        self::assertSame(['02/01/2026', '02/01/2026', 'custom'], $serializer->normalize($dates));
        self::assertSame(['02/01/2026', '02/01/2026', 'custom'], $serializer->normalize($dates, null, ['datetime_format' => null]));
    }

    public function testCustomNormalizersReceiveTheContextOfTheList()
    {
        foreach ([true, false] as $cacheable) {
            $custom = new class($cacheable) implements NormalizerInterface {
                public array $calls = [];

                public function __construct(private bool $cacheable)
                {
                }

                public function normalize(mixed $data, ?string $format = null, array $context = []): string
                {
                    $this->calls[] = [$format, $context];

                    return 'custom';
                }

                public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
                {
                    return $data instanceof ListedCount && isset($context['mine']);
                }

                public function getSupportedTypes(?string $format): array
                {
                    return [ListedCount::class => $this->cacheable];
                }
            };
            $serializer = self::serializer($custom);
            for ($i = 0; $i < 2; ++$i) {
                self::assertSame(['custom', ['custom', 3]], $serializer->normalize([new ListedCount(1), [new ListedCount(2), 3]], 'json', ['mine' => $i]));
            }
            self::assertSame([['json', ['mine' => 0]], ['json', ['mine' => 0]], ['json', ['mine' => 1]], ['json', ['mine' => 1]]], $custom->calls);
        }
    }

    public function testEmptyListsIteratorsAndDeepLists()
    {
        $serializer = self::serializer();
        $deep = $expected = [1, 2];
        for ($i = 0; $i < 200; ++$i) {
            $deep = [$deep, new ArrayObject([$i, null])];
            $expected = [$expected, [$i, null]];
        }
        self::assertSame($expected, $serializer->normalize($deep));
        self::assertSame([[], []], $serializer->normalize([[], []]));
        self::assertEquals([new ArrayObject(), 1], $serializer->normalize([[], 1], null, ['empty_array_as_object' => true]));

        $serializer = new Serializer([], [], ['empty_array_as_object' => true]);
        self::assertEquals([new ArrayObject(), [1, new ArrayObject()]], $serializer->normalize([[], [1, []]]));
        self::assertSame([[], 1], $serializer->normalize([[], 1], null, ['empty_array_as_object' => false]));
    }

    private static function serializer(NormalizerInterface ...$first): Serializer
    {
        return new Serializer([...$first, new DateTimeNormalizer(), new ObjectNormalizer(new ClassMetadataFactory(new AttributeLoader()))]);
    }
}

class ListedItem
{
    private string $name = 'n';
    private int $ratio = 2;
    private int $code = 7;
    private string $shadow = 'parent';

    public function __construct(
        private ?self $parent = null,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRatio(): float
    {
        return $this->ratio;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function getShadow()
    {
        return $this->shadow;
    }

    public function getComputed(): string
    {
        return strtoupper($this->name);
    }
}

final class ListedChild extends ListedItem
{
    private string $shadow = 'child';

    public function getOwn(): string
    {
        return $this->shadow;
    }
}

final class ListedCount
{
    private $count;

    public function __construct($count)
    {
        $this->count = $count;
    }

    public function getCount(): int
    {
        return $this->count;
    }
}

final class ListedMagic
{
    private $value = 'set';

    public function getValue()
    {
        return $this->value;
    }

    public function clear(): void
    {
        unset($this->value);
    }

    public function __get(string $name): string
    {
        return 'magic '.$name;
    }
}

final class ListedId
{
    private int $id;

    public function __construct(?int $id = null)
    {
        if (null !== $id) {
            $this->id = $id;
        }
    }

    public function getId(): int
    {
        return $this->id;
    }
}

final class ListedDate extends DateTimeImmutable
{
    public function format(string $format): string
    {
        return 'custom';
    }
}
