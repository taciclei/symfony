<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\RustTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ScalarConstraintsTest extends TestCase
{
    private const UUID = '018f4b5e-7c1a-7b3e-9d2f-3a4b5c6d7e8f';

    /** @param list<string> $codes */
    #[DataProvider('getCertainValues')]
    public function testRustGivesTheSameViolations(Constraint $constraint, mixed $value, array $codes = [])
    {
        self::assertSame($codes, self::validate($constraint, $value, true));
    }

    public static function getCertainValues(): iterable
    {
        yield 'UUID' => [new Assert\Uuid(), self::UUID];
        yield 'uppercase UUID' => [new Assert\Uuid(), strtoupper(self::UUID)];
        yield 'no UUID' => [new Assert\Uuid(), null];
        yield 'empty UUID' => [new Assert\Uuid(), ''];
        yield 'version of a UUID' => [new Assert\Uuid(versions: [4, 7]), self::UUID];
        yield 'short UUID' => [new Assert\Uuid(), substr(self::UUID, 1, -1), [Assert\Uuid::INVALID_HYPHEN_PLACEMENT_ERROR]];
        yield 'truncated UUID' => [new Assert\Uuid(), substr(self::UUID, 0, -1), [Assert\Uuid::TOO_SHORT_ERROR]];
        yield 'missing hyphen' => [new Assert\Uuid(), str_replace('-', '', self::UUID), [Assert\Uuid::INVALID_HYPHEN_PLACEMENT_ERROR]];
        yield 'characters of a UUID' => [new Assert\Uuid(message: 'Non : {{ value }}'), 'x'.self::UUID, [Assert\Uuid::INVALID_CHARACTERS_ERROR]];
        yield 'long UUID' => [new Assert\Uuid(), self::UUID."\n", [Assert\Uuid::TOO_LONG_ERROR]];
        yield 'other version' => [new Assert\Uuid(versions: 4), self::UUID, [Assert\Uuid::INVALID_VERSION_ERROR]];
        yield 'version without time' => [new Assert\Uuid(versions: Assert\Uuid::TIME_BASED_VERSIONS), '018f4b5e-7c1a-4b3e-9d2f-3a4b5c6d7e8f', [Assert\Uuid::INVALID_TIME_BASED_VERSION_ERROR]];
        yield 'three errors' => [new Assert\Uuid(), '018f4b5e-7c1a-ab3e-7d2f-3a4b5c6d7e8f0', [Assert\Uuid::TOO_LONG_ERROR, Assert\Uuid::INVALID_VERSION_ERROR, Assert\Uuid::INVALID_VARIANT_ERROR]];
        yield 'loose UUID' => [new Assert\Uuid(strict: false), '{'.str_replace('-', '', self::UUID).'}'];
        yield 'loose UUID with hyphens' => [new Assert\Uuid(strict: false), '018f-4b5e-7c1a-0b3e-0d2f-3a4b-5c6d-7e8f'];
        yield 'long loose UUID' => [new Assert\Uuid(strict: false), str_replace('-', '', self::UUID).'0', [Assert\Uuid::TOO_LONG_ERROR]];
        yield 'loose UUID with a wrong hyphen' => [new Assert\Uuid(strict: false), '018-f4b5e7c1a7b3e9d2f3a4b5c6d7e8f', [Assert\Uuid::INVALID_HYPHEN_PLACEMENT_ERROR]];
        yield 'ULID' => [new Assert\Ulid(), '01ARZ3NDEKTSV4RRFFQ69G5FAV'];
        yield 'ULID in base 58' => [new Assert\Ulid(format: Assert\Ulid::FORMAT_BASE_58), '1BKocMc5BnrVcuq2ti4Eqm'];
        yield 'ULID in RFC 4122' => [new Assert\Ulid(format: Assert\Ulid::FORMAT_RFC_4122), self::UUID];
        yield 'short ULID' => [new Assert\Ulid(), '01ARZ3NDEKTSV4RRFFQ69G5FA', [Assert\Ulid::TOO_SHORT_ERROR]];
        yield 'long ULID' => [new Assert\Ulid(), '01ARZ3NDEKTSV4RRFFQ69G5FAVA', [Assert\Ulid::TOO_LONG_ERROR]];
        yield 'large ULID' => [new Assert\Ulid(), '81ARZ3NDEKTSV4RRFFQ69G5FAV', [Assert\Ulid::TOO_LARGE_ERROR]];
        yield 'characters of a ULID' => [new Assert\Ulid(), '01ARZ3NDEKTSV4RRFFQ69G5FAU', [Assert\Ulid::INVALID_CHARACTERS_ERROR]];
        yield 'hyphens of a ULID' => [new Assert\Ulid(format: Assert\Ulid::FORMAT_RFC_4122), '018f4b5e7-c1a-7b3e-9d2f-3a4b5c6d7e8f', [Assert\Ulid::INVALID_FORMAT_ERROR]];
        yield 'equal texts' => [new Assert\EqualTo('v1'), 'v1'];
        yield 'equal numbers' => [new Assert\EqualTo('1e1'), '10'];
        yield 'number equal to a text' => [new Assert\EqualTo('10'), 10.0];
        yield 'other text' => [new Assert\EqualTo('v1'), 'v2', [Assert\EqualTo::NOT_EQUAL_ERROR]];
        yield 'text and zero' => [new Assert\EqualTo(0), 'v2', [Assert\EqualTo::NOT_EQUAL_ERROR]];
        yield 'not equal' => [new Assert\NotEqualTo(3), 4];
        yield 'equal to a flag' => [new Assert\NotEqualTo(true), 3, [Assert\NotEqualTo::IS_EQUAL_ERROR]];
        yield 'identical' => [new Assert\IdenticalTo(1.5), 1.5];
        yield 'negative zero' => [new Assert\IdenticalTo(0.0), -0.0];
        yield 'other type' => [new Assert\IdenticalTo('1'), 1, [Assert\IdenticalTo::NOT_IDENTICAL_ERROR]];
        yield 'same number in another text' => [new Assert\IdenticalTo('1.0'), '1', [Assert\IdenticalTo::NOT_IDENTICAL_ERROR]];
        yield 'different bytes' => [new Assert\IdenticalTo("\xff"), "\xfe", [Assert\IdenticalTo::NOT_IDENTICAL_ERROR]];
        yield 'not identical' => [new Assert\NotIdenticalTo(1), 1.0];
        yield 'identical flag' => [new Assert\NotIdenticalTo(false), false, [Assert\NotIdenticalTo::IS_IDENTICAL_ERROR]];
        yield 'true' => [new Assert\IsTrue(), true];
        yield 'text for true' => [new Assert\IsTrue(), '1'];
        yield 'not true' => [new Assert\IsTrue(), 1.0, [Assert\IsTrue::NOT_TRUE_ERROR]];
        yield 'object is not true' => [new Assert\IsTrue(), new \stdClass(), [Assert\IsTrue::NOT_TRUE_ERROR]];
        yield 'false' => [new Assert\IsFalse(), 0];
        yield 'not false' => [new Assert\IsFalse(), '', [Assert\IsFalse::NOT_FALSE_ERROR]];
        yield 'null' => [new Assert\IsNull(), null];
        yield 'not null' => [new Assert\IsNull(), 0, [Assert\IsNull::NOT_NULL_ERROR]];
    }

    /** @param list<string|null> $codes */
    #[DataProvider('getUncertainValues')]
    public function testPhpKeepsUncertainValues(Constraint $constraint, mixed $value, array $codes = [])
    {
        self::assertSame($codes, self::validate($constraint, $value, false));
    }

    public static function getUncertainValues(): iterable
    {
        $text = new class('018f4b5e-7c1a-7b3e-9d2f-3a4b5c6d7e8f') {
            public function __construct(private string $text)
            {
            }

            public function __toString(): string
            {
                return $this->text;
            }
        };
        yield 'object with a UUID' => [new Assert\Uuid(), $text];
        yield 'number for a UUID' => [new Assert\Uuid(), 12, [Assert\Uuid::TOO_SHORT_ERROR]];
        yield 'array for a UUID' => [new Assert\Uuid(), [], [null]];
        yield 'UUID with a normalizer' => [new Assert\Uuid(normalizer: 'trim'), ' '.self::UUID];
        yield 'versions that are texts' => [new Assert\Uuid(versions: ['7']), self::UUID];
        yield 'wrapped nothing' => [new Assert\Uuid(strict: false), '{}', [Assert\Uuid::TOO_SHORT_ERROR]];
        yield 'object equal to a text' => [new Assert\EqualTo(self::UUID), $text];
        yield 'equal dates' => [new Assert\EqualTo('2026-01-01'), new \DateTimeImmutable('2026-01-01')];
        yield 'equal arrays' => [new Assert\IdenticalTo([1]), [1]];
        yield 'path of a property' => [new Assert\EqualTo(propertyPath: 'other'), 'other'];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFunctionsOfTheNamespaceAreCalled()
    {
        eval('namespace Symfony\Component\Validator\Constraints; function ctype_xdigit($text) { return false; }');
        self::assertSame([Assert\Uuid::INVALID_CHARACTERS_ERROR], self::validate(new Assert\Uuid(), self::UUID, false));
    }

    /**
     * A contextual validator never calls Rust.
     *
     * @return list<string|null>
     */
    private static function validate(Constraint $constraint, mixed $value, bool $certain): array
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $validator->getMetadataFor(ScalarValue::class)->addPropertyConstraint('value', $constraint);
        $object = new ScalarValue($value);
        // PHP handles the first use of each class and each function of a request.
        for ($i = 0; $i < 4; ++$i) {
            $violations = array_map(static fn ($violation) => (array) $violation, iterator_to_array($validator->validate($object)));
            $expected = $validator->startContext($object)->validate($object)->getViolations();
            self::assertSame(array_map(static fn ($violation) => (array) $violation, iterator_to_array($expected)), $violations);
        }
        self::assertSame($certain, self::isCertain($validator, $object) ?? $certain);

        return array_map(static fn ($violation) => $violation->getCode(), iterator_to_array($expected));
    }

    private static function isCertain(ValidatorInterface $validator, object $value): ?bool
    {
        if (!\extension_loaded('symfony_rust')) {
            return null;
        }
        // After refusals for the same class, Rust leaves up to 64 values to PHP.
        for ($i = 0; $i <= 64; ++$i) {
            if (symfony_rust_violations($validator, $value, null, null)) {
                return true;
            }
        }

        return false;
    }
}

final class ScalarValue
{
    public string $other = 'other';

    public function __construct(public mixed $value)
    {
    }
}
