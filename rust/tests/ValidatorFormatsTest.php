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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;

/**
 * The constraints on codes, numbers and dates with a fixed format.
 */
final class ValidatorFormatsTest extends TestCase
{
    #[DataProvider('provideFormats')]
    public function testFormats(Constraint $constraint, string $value, ?string $code)
    {
        self::assertCodes($constraint, $value, null === $code ? [] : [$code]);
    }

    public static function provideFormats(): iterable
    {
        yield [new Assert\Blank(), '', null];
        yield [new Assert\Blank(), 'a', Assert\Blank::NOT_BLANK_ERROR];
        yield [new Assert\Time(), '23:59:59', null];
        yield [new Assert\Time(), '24:00:00', Assert\Time::INVALID_TIME_ERROR];
        yield [new Assert\Time(), "23:59:59\n", Assert\Time::INVALID_FORMAT_ERROR];
        yield [new Assert\Time(withSeconds: false), '23:59', null];
        yield [new Assert\Luhn(), '4242424242424242', null];
        yield [new Assert\Luhn(), '4242424242424241', Assert\Luhn::CHECKSUM_FAILED_ERROR];
        yield [new Assert\Luhn(), '4242 4242', Assert\Luhn::INVALID_CHARACTERS_ERROR];
        yield [new Assert\Iban(), 'FR76 3000 6000 0112 3456 7890 189', null];
        yield [new Assert\Iban(), "gb82\u{A0}west12345698765432", null];
        yield [new Assert\Iban(), 'FR7630006000011234567890188', Assert\Iban::CHECKSUM_FAILED_ERROR];
        yield [new Assert\Iban(), 'FR763000600001123456789018', Assert\Iban::INVALID_FORMAT_ERROR];
        yield [new Assert\Iban(), 'ZZ76', Assert\Iban::NOT_SUPPORTED_COUNTRY_CODE_ERROR];
        yield [new Assert\Iban(), '1234', Assert\Iban::INVALID_COUNTRY_CODE_ERROR];
        yield [new Assert\Iban(), 'FR-76', Assert\Iban::INVALID_CHARACTERS_ERROR];
        yield [new Assert\Bic(), 'BNPA GPPP', null];
        yield [new Assert\Bic(), 'BNPAGPP', Assert\Bic::INVALID_LENGTH_ERROR];
        yield [new Assert\Bic(), 'bnpaGPpp', Assert\Bic::INVALID_CASE_ERROR];
        yield [new Assert\Bic(mode: 'case-insensitive'), 'bnpagppp', null];
        yield [new Assert\Isbn(), '978-2-07-036822-8', null];
        yield [new Assert\Isbn(), '2-07-036822-1', Assert\Isbn::CHECKSUM_FAILED_ERROR];
        yield [new Assert\Isbn(), '97820703682', Assert\Isbn::TYPE_NOT_RECOGNIZED_ERROR];
        yield [new Assert\Isbn('isbn10'), '978-2-07-036822-8', Assert\Isbn::TOO_LONG_ERROR];
        yield [new Assert\Hostname(), 'example.com', null];
        yield [new Assert\Hostname(), 'app.localhost', Assert\Hostname::INVALID_HOSTNAME_ERROR];
        yield [new Assert\Hostname(requireTld: false), 'app', null];
        yield [new Assert\Hostname(), '-a.com', Assert\Hostname::INVALID_HOSTNAME_ERROR];
        yield [new Assert\MacAddress(), '00:1b:44:11:3a:b7', null];
        yield [new Assert\MacAddress(type: 'local_all'), '00:1b:44:11:3a:b7', Assert\MacAddress::INVALID_MAC_ERROR];
        yield [new Assert\CardScheme('VISA'), '4242424242424242', null];
        yield [new Assert\CardScheme(['AMEX', 'JCB']), '4242424242424242', Assert\CardScheme::INVALID_FORMAT_ERROR];
        yield [new Assert\CardScheme('VISA'), 'card', Assert\CardScheme::NOT_NUMERIC_ERROR];
        yield [new Assert\Cidr(), '10.0.0.0/8', null];
        yield [new Assert\Cidr(), '::1/128', null];
        yield [new Assert\Cidr(), '10.0.0.0/33', Assert\Cidr::OUT_OF_RANGE_ERROR];
        yield [new Assert\Cidr(), '10.0.0/8', Assert\Cidr::INVALID_CIDR_ERROR];
        yield [new Assert\DateTime(), '2027-01-02 03:04:05', null];
        yield [new Assert\DateTime(), '2027-02-30 03:04:05', Assert\DateTime::INVALID_DATE_ERROR];
        yield [new Assert\DateTime(), '2027-01-02', Assert\DateTime::INVALID_FORMAT_ERROR];
        yield [new Assert\DateTime('Y-m-d+'), '2027-01-02 and more', null];
    }

    public function testDivisibleBy()
    {
        self::assertCodes(new Assert\DivisibleBy(3), -9, []);
        self::assertCodes(new Assert\DivisibleBy(3), 10, [Assert\DivisibleBy::NOT_DIVISIBLE_BY]);
        self::assertCodes(new Assert\DivisibleBy(0), 10, [Assert\DivisibleBy::NOT_DIVISIBLE_BY]);
        self::assertCodes(new Assert\DivisibleBy(0.5), 1.5, []);
    }

    public function testTheParametersOfAMask()
    {
        foreach (self::violations(new Assert\Cidr(netmaskMin: 8), '10.0.0.0/33') as $violation) {
            self::assertSame(['{{ min }}' => 8, '{{ max }}' => 32], $violation->getParameters());
            self::assertSame('The value of the netmask should be between 8 and 32.', $violation->getMessage());
        }
    }

    public function testTheErrorsOfTheLastDate()
    {
        foreach (self::violations(new Assert\DateTime(), 'text') as $violation) {
            self::assertSame(['{{ value }}' => '"text"', '{{ format }}' => '"Y-m-d H:i:s"'], $violation->getParameters());
            self::assertNotFalse(DateTimeImmutable::getLastErrors());
        }
        self::assertCodes(new Assert\DateTime(), '2027-01-02 03:04:05', []);
        self::assertFalse(DateTimeImmutable::getLastErrors());
    }

    #[RequiresPhpExtension('intl')]
    public function testCodes()
    {
        foreach ([
            [new Assert\Country(), 'FR', 'FRA', Assert\Country::NO_SUCH_COUNTRY_ERROR],
            [new Assert\Country(alpha3: true), 'FRA', 'FR', Assert\Country::NO_SUCH_COUNTRY_ERROR],
            [new Assert\Currency(), 'EUR', 'eur', Assert\Currency::NO_SUCH_CURRENCY_ERROR],
            [new Assert\Language(), 'fr', 'apc', Assert\Language::NO_SUCH_LANGUAGE_ERROR],
            [new Assert\Language(alpha3: true), 'fre', 'fr', Assert\Language::NO_SUCH_LANGUAGE_ERROR],
            [new Assert\Locale(), 'fr-FR', 'xx_YY', Assert\Locale::NO_SUCH_LOCALE_ERROR],
            [new Assert\Timezone(), 'Europe/Paris', 'Mars/Phobos', Assert\Timezone::TIMEZONE_IDENTIFIER_ERROR],
            [new Assert\Timezone(zone: DateTimeZone::ASIA), 'Asia/Tokyo', 'Europe/Paris', Assert\Timezone::TIMEZONE_IDENTIFIER_IN_ZONE_ERROR],
            [new Assert\Timezone(zone: DateTimeZone::PER_COUNTRY, countryCode: 'FR'), 'Europe/Paris', 'Asia/Tokyo', Assert\Timezone::TIMEZONE_IDENTIFIER_IN_COUNTRY_ERROR],
            [new Assert\Bic(), 'BNPAFRPP', 'BNPAZZPP', Assert\Bic::INVALID_COUNTRY_CODE_ERROR],
        ] as [$constraint, $valid, $invalid, $code]) {
            self::assertCodes($constraint, $valid, []);
            self::assertCodes($constraint, $invalid, [$code]);
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testTheCodesThatUsersAssign()
    {
        $previous = Countries::withUserAssigned();
        try {
            foreach ([true, false, true] as $assigned) {
                Countries::withUserAssigned($assigned);
                self::assertCodes(new Assert\Country(), 'XK', $assigned ? [] : [Assert\Country::NO_SUCH_COUNTRY_ERROR]);
            }
        } finally {
            Countries::withUserAssigned($previous);
        }
    }

    public function testSequentiallyStopsAtTheFirstFailure()
    {
        $constraint = new Assert\Sequentially([new Assert\NotBlank(), new Assert\Length(min: 3), new Assert\Regex('/^\d+$/')]);
        self::assertCodes($constraint, '', [Assert\NotBlank::IS_BLANK_ERROR]);
        self::assertCodes($constraint, 'a', [Assert\Length::TOO_SHORT_ERROR]);
        self::assertCodes($constraint, 'abc', [Assert\Regex::REGEX_FAILED_ERROR]);
        self::assertCodes($constraint, '123', []);
        self::assertCodes(new Assert\Sequentially([new Assert\Json(), new Assert\Length(max: 1)]), '{]', [Assert\Json::INVALID_JSON_ERROR]);
    }

    private static function assertCodes(Constraint $constraint, mixed $value, array $codes): void
    {
        $validator = Validation::createValidator();
        for ($i = 0; $i < 6; ++$i) {
            $violations = $validator->validate($value, $constraint);
            self::assertSame($codes, array_map(static fn (ConstraintViolationInterface $violation) => $violation->getCode(), iterator_to_array($violations)));
            foreach ($violations as $violation) {
                self::assertSame($value, $violation->getInvalidValue());
            }
        }
    }

    /**
     * @return iterable<ConstraintViolationInterface>
     */
    private static function violations(Constraint $constraint, mixed $value): iterable
    {
        $validator = Validation::createValidator();
        for ($i = 0; $i < 6; ++$i) {
            $violations = $validator->validate($value, $constraint);
            self::assertCount(1, $violations);
            yield $violations[0];
        }
    }
}
