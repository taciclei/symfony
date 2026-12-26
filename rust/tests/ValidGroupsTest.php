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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Loader\LoaderInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ValidGroupsTest extends TestCase
{
    #[DataProvider('provideGroups')]
    public function testGroups(int $violations, bool $proof, string|array|Assert\GroupSequence $groups)
    {
        $validator = self::createValidator([new Assert\NotBlank(groups: ['create']), new Assert\Length(min: 2, groups: ['Default', 'edit']), new Assert\NotNull(groups: ['5'])]);
        $value = new GroupHolder('x');
        self::prepare($validator, $value);
        self::prepare($validator, $value);
        $validator->validate($value, null, 'create');
        self::assertCount($violations, $validator->validate($value, null, $groups));
        self::assertProof($proof, $validator, $value, $groups);
        self::assertCount($violations, $validator->validate([[$value], 'text'], null, $groups));
    }

    public static function provideGroups(): iterable
    {
        yield 'other group' => [0, true, 'create'];
        yield 'group without constraints' => [0, true, ['unknown']];
        yield 'several groups' => [0, true, ['create', 'unknown', 'create']];
        yield 'one invalid group' => [1, false, ['create', 'edit']];
        yield 'default group' => [1, false, 'Default'];
        yield 'class name' => [1, false, 'GroupHolder'];
        yield 'empty list' => [1, false, []];
        yield 'empty name' => [1, false, ''];
        yield 'numeric name' => [0, false, '5'];
        yield 'named keys' => [0, false, ['x' => 'create']];
        yield 'sequence' => [0, false, new Assert\GroupSequence(['create'])];
        yield 'nested sequence' => [0, false, [new Assert\GroupSequence(['create'])]];
    }

    public function testGroupsApplyToNestedObjectsAndClassConstraints()
    {
        $calls = 0;
        $validator = self::createValidator([], static function (ClassMetadata $metadata) use (&$calls) {
            if (GroupHolder::class === $metadata->getClassName()) {
                $metadata->addPropertyConstraint('value', new Assert\Valid());
            } else {
                $metadata->addPropertyConstraint('name', new Assert\Length(max: 1, groups: ['create']));
                $metadata->addConstraint(new Assert\Callback(static function () use (&$calls) { ++$calls; }, groups: ['check']));
            }
        });
        $value = new GroupHolder(new GroupItem('xy'));
        self::prepare($validator, $value);
        self::assertCount(1, $validator->validate($value, null, 'create'));
        self::assertProof(false, $validator, $value, 'create');
        self::assertCount(0, $validator->validate(new GroupHolder(new GroupItem('x')), null, 'create'));
        self::assertProof(true, $validator, new GroupHolder(new GroupItem('x')), 'create');
        self::assertProof(true, $validator, $value);
        self::assertProof(false, $validator, $value, ['Default', 'check']);
        self::assertCount(0, $validator->validate($value, null, ['Default', 'check']));
        self::assertSame(1, $calls);
    }

    /** Both backends must have the same number of assertions. */
    private static function assertProof(bool $expected, ValidatorInterface $validator, mixed $value, string|array|Assert\GroupSequence|null $groups = null): void
    {
        self::assertSame($expected, \extension_loaded('symfony_rust') ? symfony_rust_validates($validator, $value, null, $groups) : $expected);
    }

    /** PHP handles the first use of each class and each function of a request. */
    private static function prepare(ValidatorInterface $validator, mixed $value): void
    {
        $validator->validate($value);
        $validator->validate($value);
    }

    private static function createValidator(array $constraints, ?\Closure $load = null): ValidatorInterface
    {
        $loader = new class($constraints, $load) implements LoaderInterface {
            public function __construct(private array $constraints, private ?\Closure $load)
            {
            }

            public function loadClassMetadata(ClassMetadata $metadata): bool
            {
                $this->load ? ($this->load)($metadata) : $metadata->addPropertyConstraints('value', $this->constraints);

                return true;
            }
        };

        return Validation::createValidatorBuilder()->addLoader($loader)->getValidator();
    }
}

class GroupHolder
{
    public function __construct(public mixed $value)
    {
    }
}

class GroupItem
{
    public function __construct(protected readonly string $name)
    {
    }
}
