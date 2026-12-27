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
        yield 'URL' => [new Assert\Url(), 'https://user:pass@api.example.com:8080/a%20b/?c[]=d#e'];
        yield 'empty URL' => [new Assert\Url(), ''];
        yield 'uppercase protocol' => [new Assert\Url(), 'HTTP://example.com'];
        yield 'any protocol' => [new Assert\Url(protocols: ['*']), 'svn+ssh://example.com'];
        yield 'relative URL' => [new Assert\Url(relativeProtocol: true), '//example.com/a'];
        yield 'URL without a domain' => [new Assert\Url(requireTld: false), 'http://localhost:80'];
        yield 'final point' => [new Assert\Url(), 'http://localhost.'];
        yield 'other protocol' => [new Assert\Url(protocols: ['ftp']), 'https://example.com', [Assert\Url::INVALID_URL_ERROR]];
        yield 'space in a URL' => [new Assert\Url(message: 'Non : {{ value }}'), 'https://example.com/a b', [Assert\Url::INVALID_URL_ERROR]];
        yield 'final newline' => [new Assert\Url(), "https://example.com\n", [Assert\Url::INVALID_URL_ERROR]];
        yield 'wrong encoding' => [new Assert\Url(), 'https://example.com/%4', [Assert\Url::INVALID_URL_ERROR]];
        yield 'missing domain' => [new Assert\Url(tldMessage: 'Où ? {{ value }}'), 'https://localhost', [Assert\Url::MISSING_TLD_ERROR]];
        yield 'address instead of a domain' => [new Assert\Url(), 'https://127.0.0.1/', [Assert\Url::MISSING_TLD_ERROR]];
        yield 'text like an address' => [new Assert\Url(), 'https://127.0.0.256/'];
        yield 'date' => [new Assert\Date(), '2024-02-29'];
        yield 'missing day' => [new Assert\Date(), '2025-02-29', [Assert\Date::INVALID_DATE_ERROR]];
        yield 'date and time' => [new Assert\Date(), '2025-02-28 10:00', [Assert\Date::INVALID_FORMAT_ERROR]];
        yield 'JSON' => [new Assert\Json(), '{"a": [1, null]}'];
        yield 'wrong JSON' => [new Assert\Json(), '{a: 1}', [Assert\Json::INVALID_JSON_ERROR]];
        yield 'IPv4' => [new Assert\Ip(), '127.0.0.1'];
        yield 'IPv6' => [new Assert\Ip(version: Assert\Ip::V6), '2001:db8::1'];
        yield 'any address' => [new Assert\Ip(version: Assert\Ip::ALL), '::1'];
        yield 'leading zero' => [new Assert\Ip(), '127.0.0.01', [Assert\Ip::INVALID_IP_ERROR]];
        yield 'address with a space' => [new Assert\Ip(), ' 127.0.0.1', [Assert\Ip::INVALID_IP_ERROR]];
        yield 'IPv6 instead of IPv4' => [new Assert\Ip(), '::1', [Assert\Ip::INVALID_IP_ERROR]];
        yield 'IPv4 instead of IPv6' => [new Assert\Ip(version: Assert\Ip::V6), '127.0.0.1', [Assert\Ip::INVALID_IP_ERROR]];
        yield 'items' => [new Assert\All([new Assert\NotBlank(), new Assert\Length(max: 3)]), ['a', 'k' => 'bcd']];
        yield 'no items' => [new Assert\All([new Assert\NotBlank()]), []];
        yield 'items without a value' => [new Assert\All([new Assert\NotBlank()]), null];
        yield 'wrong items' => [new Assert\All([new Assert\NotNull(), new Assert\Positive()]), [null, -1, 'k' => null, 3 => 0], [Assert\NotNull::IS_NULL_ERROR, Assert\Positive::TOO_LOW_ERROR, Assert\NotNull::IS_NULL_ERROR, Assert\Positive::TOO_LOW_ERROR]];
        yield 'items of another group' => [new Assert\All([new Assert\NotNull(groups: ['other']), new Assert\NotBlank()]), [null], [Assert\NotBlank::IS_BLANK_ERROR]];
        yield 'different items' => [new Assert\Unique(), [1, '1', true, null, 'a', '']];
        yield 'same item' => [new Assert\Unique(), ['a', 2, 'b', 2, 'a'], [Assert\Unique::IS_NOT_UNIQUE]];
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
        yield 'URL with other characters' => [new Assert\Url(), 'https://münchen.de/é'];
        yield 'IPv6 in a URL' => [new Assert\Url(requireTld: false), 'http://[::1]/'];
        yield 'pattern as a protocol' => [new Assert\Url(protocols: ['https?']), 'http://example.com'];
        yield 'very long URL' => [new Assert\Url(), 'https://example.com/'.str_repeat('a', 1000)];
        yield 'port of a URL' => [new Assert\Url(), 'https://example.com:65535'];
        yield 'object with a date' => [new Assert\Date(), new \ArrayObject(), [null]];
        yield 'very long JSON' => [new Assert\Json(), '['.str_repeat(' ', 1 << 16).']'];
        yield 'wrong IPv6' => [new Assert\Ip(version: Assert\Ip::V6), '1:::2', [Assert\Ip::INVALID_IP_ERROR]];
        yield 'public address' => [new Assert\Ip(version: Assert\Ip::V4_ONLY_PUBLIC), '8.8.8.8'];
        yield 'objects as items' => [new Assert\All([new Assert\NotNull()]), [new \stdClass()]];
        yield 'custom constraint of the items' => [new Assert\All([new Assert\Currency()]), ['EUR']];
        yield 'floats' => [new Assert\Unique(), [1.5, 2.5]];
        yield 'every duplicate' => [new Assert\Unique(stopOnFirstError: false), [1, 1, 1], [Assert\Unique::IS_NOT_UNIQUE, Assert\Unique::IS_NOT_UNIQUE]];
        yield 'path of a property' => [new Assert\EqualTo(propertyPath: 'other'), 'other'];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFunctionsOfTheNamespaceAreCalled()
    {
        eval('namespace Symfony\Component\Validator\Constraints; function ctype_xdigit($text) { return false; }');
        self::assertSame([Assert\Uuid::INVALID_CHARACTERS_ERROR], self::validate(new Assert\Uuid(), self::UUID, false));
    }

    public function testTheItemsAreCheckedInEachGroup()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $validator->getMetadataFor(ScalarValue::class)->addPropertyConstraint('value', new Assert\All([new Assert\NotNull(groups: ['a', 'b']), new Assert\NotBlank(groups: ['b'])], ['a', 'b']));
        $object = new ScalarValue([1, null]);
        for ($i = 0; $i < 4; ++$i) {
            $codes = array_map(static fn ($violation) => $violation->getCode(), iterator_to_array($validator->validate($object, null, ['a', 'b'])));
            self::assertSame([Assert\NotNull::IS_NULL_ERROR, Assert\NotNull::IS_NULL_ERROR, Assert\NotBlank::IS_BLANK_ERROR], $codes);
            self::assertCount(1, $validator->validate($object, null, ['a', 'a']));
        }
    }

    public function testTheLastErrorIsTheOneOfTheLastText()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $validator->getMetadataFor(ScalarValue::class)->addPropertyConstraint('value', new Assert\Json());
        $violations = [];
        foreach (['1', '{', '{}', '[', '[]'] as $text) {
            $violations[$text] = [\count($validator->validate(new ScalarValue($text))), json_last_error()];
        }
        self::assertSame(['1' => [0, 0], '{' => [1, 4], '{}' => [0, 0], '[' => [1, 4], '[]' => [0, 0]], $violations);
    }

    public function testJsonIsParsedInTheOrderOfTheGroups()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $validator->getMetadataFor(ScalarValue::class)
            ->addPropertyConstraint('value', new Assert\Json(groups: ['a', 'b']))
            ->addPropertyConstraint('value', new Assert\Json(message: 'Other', groups: ['a']))
            ->addPropertyConstraint('second', new Assert\Json(groups: ['b']));
        $results = [];
        foreach ([['{}', '['], ['{', '[]'], ['{', '['], ['[]', '1']] as [$value, $second]) {
            $object = new ScalarValue($value, $second);
            for ($i = 0; $i < 4; ++$i) {
                $violations = $validator->validate($object, null, ['a', 'b']);
                $results[$value.' '.$second][] = array_map(static fn ($violation) => $violation->getPropertyPath().' '.$violation->getMessage(), iterator_to_array($violations)) + [3 => json_last_error()];
            }
        }
        $message = 'This value should be valid JSON.';
        self::assertSame([
            '{} [' => array_fill(0, 4, ['second '.$message, 3 => 4]),
            '{ []' => array_fill(0, 4, ['value '.$message, 'value Other', 3 => 0]),
            '{ [' => array_fill(0, 4, ['value '.$message, 'value Other', 'second '.$message, 4]),
            '[] 1' => array_fill(0, 4, [3 => 0]),
        ], $results);
    }

    public function testRustReadsAJsonOnlyIfItKeepsTheObject()
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $validator->getMetadataFor(ScalarValue::class)
            ->addPropertyConstraint('value', new Assert\Json())
            ->addPropertyConstraint('second', new Assert\Url());
        for ($i = 0; $i < 4; ++$i) {
            self::assertCount(1, $validator->validate(new ScalarValue('{', 'http://a.b')));
        }
        json_decode('1');
        if (\function_exists('symfony_rust_violations')) {
            symfony_rust_violations($validator, new ScalarValue('{', 'http://é.b'), null, null);
        }
        self::assertSame(\JSON_ERROR_NONE, json_last_error());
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

    public function __construct(public mixed $value, public mixed $second = null)
    {
    }
}
