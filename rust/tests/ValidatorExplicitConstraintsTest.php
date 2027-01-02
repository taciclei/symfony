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
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Exception\NoSuchMetadataException;
use Symfony\Component\Validator\Validation;

/**
 * Constraints given to validate() for a list of objects or several groups.
 */
final class ValidatorExplicitConstraintsTest extends TestCase
{
    public function testTheObjectsOfAListAreValidated()
    {
        $list = [new ExplicitLine('a'), 'text', 'other' => [new ExplicitLine('')]];
        foreach ([new Assert\Valid(), [new Assert\Valid()], [new Assert\NotNull(), new Assert\Valid()]] as $constraints) {
            self::assertPaths(['[other][0].sku'], $list, $constraints);
        }
        self::assertPaths([], null, new Assert\Valid());
    }

    public function testTheConstraintsOfTheListComeFirst()
    {
        $list = [new ExplicitLine('')];
        self::assertPaths(['', '[0].sku'], $list, [new Assert\Valid(), new Assert\Count(min: 2)]);
    }

    public function testValidInAnotherGroup()
    {
        $list = [new ExplicitLine('')];
        self::assertPaths([], $list, new Assert\Valid(groups: ['create']));
        self::assertPaths([], $list, new Assert\Valid(groups: ['create'], restrictGroups: false));
        self::assertPaths(['[0].sku'], $list, new Assert\Valid(groups: ['Default'], restrictGroups: false));
    }

    public function testTheGroupsOfTheObjects()
    {
        $list = [new ExplicitLine('', 0)];
        self::assertPaths(['[0].quantity'], $list, new Assert\Valid(), 'create');
        self::assertPaths(['[0].sku', '[0].quantity'], $list, new Assert\Valid(), ['Default', 'create']);
    }

    public function testEachGroupAppliesTheConstraint()
    {
        $constraint = new Assert\NotBlank(groups: ['a', 'b']);
        self::assertPaths(['', ''], '', $constraint, ['a', 'b']);
        self::assertPaths([''], '', $constraint, ['a', 'c']);
        self::assertPaths([], '', $constraint, ['c', 'd']);
        self::assertPaths([], 'text', $constraint, ['a', 'b']);
    }

    public function testAPropertyThatOnlyPhpValidates()
    {
        $list = [new ExplicitCallback('', 'a'), new ExplicitCallback('a', '')];
        self::assertPaths(['[0].first', '[0].last', '[1].last'], $list, new Assert\Valid());
    }

    public function testAValueWithoutMetadata()
    {
        $validator = Validation::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            try {
                $validator->validate('text', new Assert\Valid());
                self::fail('A text has no metadata.');
            } catch (NoSuchMetadataException $e) {
                self::assertStringContainsString('"string"', $e->getMessage());
            }
        }
    }

    private static function assertPaths(array $paths, mixed $value, Constraint|array $constraints, string|array|null $groups = null): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        for ($i = 0; $i < 6; ++$i) {
            $violations = $validator->validate($value, $constraints, $groups);
            self::assertSame($paths, array_map(static fn (ConstraintViolationInterface $violation) => $violation->getPropertyPath(), iterator_to_array($violations)));
            foreach ($violations as $violation) {
                self::assertSame($value, $violation->getRoot());
            }
        }
    }
}

final class ExplicitLine
{
    public function __construct(
        #[Assert\NotBlank]
        public string $sku,
        #[Assert\Positive(groups: ['create'])]
        public int $quantity = 1,
    ) {
    }
}

final class ExplicitCallback
{
    public function __construct(
        #[Assert\NotBlank]
        public string $first,
        #[Assert\Length(max: 5)]
        public string $middle,
        #[Assert\Callback([self::class, 'check'])]
        public string $last = 'last',
    ) {
    }

    public static function check(mixed $value, Symfony\Component\Validator\Context\ExecutionContextInterface $context): void
    {
        $context->buildViolation('always')->addViolation();
    }
}
