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
use Psr\Container\ContainerInterface;
use Symfony\Bridge\Doctrine\Validator\DoctrineInitializer;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\ContainerConstraintValidatorFactory;
use Symfony\Component\Validator\Context\ExecutionContextFactory;
use Symfony\Component\Validator\Exception\NoSuchMetadataException;
use Symfony\Component\Validator\GroupSequenceProviderInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory;
use Symfony\Component\Validator\Mapping\Loader\LoaderInterface;
use Symfony\Component\Validator\ObjectInitializerInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\RecursiveValidator;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\Translation\TranslatorTrait;

final class ValidObjectTest extends TestCase
{
    #[DataProvider('provideValidValues')]
    public function testValidValues(Constraint $constraint, mixed $value)
    {
        $validator = self::createValidator([$constraint]);
        self::assertCount(0, self::prepare($validator, new Holder($value)));
        self::assertProof(true, $validator, new Holder($value));
        self::assertCount(0, $validator->validate(new Holder($value)));
    }

    public static function provideValidValues(): iterable
    {
        yield 'zero is not blank' => [new Assert\NotBlank(), 0];
        yield 'text "0" is not blank' => [new Assert\NotBlank(), '0'];
        yield 'allowed null' => [new Assert\NotBlank(allowNull: true), null];
        yield 'object is not blank' => [new Assert\NotBlank(), new \stdClass()];
        yield 'empty text is not null' => [new Assert\NotNull(), ''];
        yield 'code points' => [new Assert\Length(exactly: 2), 'éé'];
        yield 'bytes' => [new Assert\Length(max: 4, countUnit: Assert\Length::COUNT_BYTES), 'éé'];
        yield 'no length without a value' => [new Assert\Length(min: 2), null];
        yield 'address' => [new Assert\Email(mode: 'html5'), "a.b+c/d'e@x-y.example"];
        yield 'address without a domain' => [new Assert\Email(mode: 'html5-allow-no-tld'), 'ada@localhost'];
        yield 'empty address' => [new Assert\Email(), ''];
        yield 'default mode' => [new Assert\Email(), 'ada@example.com'];
        yield 'positive' => [new Assert\Positive(), 1];
        yield 'positive float' => [new Assert\Positive(), 0.5];
        yield 'positive text' => [new Assert\Positive(), '12.50'];
        yield 'zero' => [new Assert\PositiveOrZero(), 0];
        yield 'negative' => [new Assert\Negative(), -1];
        yield 'negative or zero' => [new Assert\NegativeOrZero(), 0];
        yield 'greater' => [new Assert\GreaterThan(5), 6];
        yield 'greater or equal' => [new Assert\GreaterThanOrEqual(5), 5];
        yield 'less' => [new Assert\LessThan(\PHP_INT_MAX), \PHP_INT_MAX - 1];
        yield 'less or equal' => [new Assert\LessThanOrEqual(5), '5'];
        yield 'range' => [new Assert\Range(min: 1, max: 100), 100];
        yield 'range of a text' => [new Assert\Range(min: 1), '42'];
        yield 'choice' => [new Assert\Choice(choices: ['name', 'price']), 'price'];
        yield 'excluded choice' => [new Assert\Choice(choices: [1], match: false), '1'];
        yield 'enumeration' => [new Assert\Choice(choices: Color::cases()), Color::Red];
        yield 'multiple choices' => [new Assert\Choice(choices: ['a', 'b', 1], multiple: true, min: 2), ['a', 1]];
        yield 'count' => [new Assert\Count(min: 1, max: 2), ['x']];
        yield 'type' => [new Assert\Type('string'), 'x'];
        yield 'types' => [new Assert\Type(['int', 'list']), [1, 2]];
        yield 'pattern' => [new Assert\Regex('/^[a-z]+(?:-[a-z]+)*$/D'), 'some-slug'];
        yield 'refused pattern' => [new Assert\Regex('/\d/', match: false), 'abc'];
        yield 'other group' => [new Assert\NotBlank(groups: ['other']), ''];
        yield 'cascade' => [new Assert\Valid(), [new Item('x'), ['y' => new Item('y')], 3, null]];
        yield 'cascade without a value' => [new Assert\Valid(), null];
    }

    #[DataProvider('provideInvalidValues')]
    public function testInvalidValues(string $message, Constraint $constraint, mixed $value)
    {
        $validator = self::createValidator([$constraint]);
        $expected = (string) self::prepare($validator, new Holder($value));
        self::assertProof(false, $validator, new Holder($value));
        self::assertStringContainsString($message, $expected);
        self::assertSame($expected, (string) $validator->validate(new Holder($value)));
    }

    public static function provideInvalidValues(): iterable
    {
        yield 'blank' => ['should not be blank', new Assert\NotBlank(), ''];
        yield 'false is blank' => ['should not be blank', new Assert\NotBlank(), false];
        yield 'empty array is blank' => ['should not be blank', new Assert\NotBlank(), []];
        yield 'null' => ['should not be null', new Assert\NotNull(), null];
        yield 'long' => ['too long', new Assert\Length(max: 1), 'éé'];
        yield 'long in bytes' => ['too long', new Assert\Length(max: 3, countUnit: Assert\Length::COUNT_BYTES), 'éé'];
        yield 'charset' => ['does not match the expected UTF-8 charset', new Assert\Length(max: 9), "\xed\xa0\x80"];
        yield 'address with a final newline' => ['not a valid email', new Assert\Email(mode: 'html5'), "ada@example.com\n"];
        yield 'address without a domain' => ['not a valid email', new Assert\Email(mode: 'html5'), 'ada@localhost'];
        yield 'not positive' => ['should be positive', new Assert\Positive(), 0];
        yield 'not a number' => ['should be positive', new Assert\Positive(), \NAN];
        yield 'out of range' => ['should be between', new Assert\Range(min: 1, max: 100), 101];
        yield 'text out of range' => ['should be a valid number', new Assert\Range(min: 1), 'x'];
        yield 'choice of another type' => ['not a valid choice', new Assert\Choice(choices: ['1']), 1];
        yield 'one wrong choice' => ['values is invalid', new Assert\Choice(choices: ['a'], multiple: true), ['a', 'b']];
        yield 'few choices' => ['at least 2 choices', new Assert\Choice(choices: ['a'], multiple: true, min: 2), ['a']];
        yield 'few elements' => ['1 element or more', new Assert\Count(min: 1), []];
        yield 'count of a text' => ['should be of type array|\Countable', new Assert\Count(min: 1), 'x'];
        yield 'type' => ['should be of type int', new Assert\Type('int'), '1'];
        yield 'pattern' => ['value is not valid', new Assert\Regex('/^[a-z]+$/'), 'A'];
        yield 'nested object' => ['value[1].name', new Assert\Valid(), [new Item('x'), new Item('')]];
    }

    #[DataProvider('provideCasesForPhp')]
    public function testUnusualValidCasesStayInPhp(Constraint $constraint, mixed $value)
    {
        $validator = self::createValidator([$constraint]);
        self::assertCount(0, self::prepare($validator, new Holder($value)));
        self::assertProof(false, $validator, new Holder($value));
        self::assertCount(0, $validator->validate(new Holder($value)));
    }

    public static function provideCasesForPhp(): iterable
    {
        yield 'normalizer' => [new Assert\NotBlank(normalizer: 'trim'), 'x'];
        yield 'charset' => [new Assert\Length(max: 9, charset: 'ISO-8859-1'), 'x'];
        yield 'graphemes' => [new Assert\Length(max: 9, countUnit: Assert\Length::COUNT_GRAPHEMES), 'x'];
        yield 'object with a text' => [new Assert\Length(max: 9), new Text()];
        yield 'text with a space' => [new Assert\Positive(), ' 1'];
        yield 'date' => [new Assert\GreaterThan('2020-01-01'), new \DateTimeImmutable('2021-01-01')];
        yield 'float in a text' => [new Assert\Range(min: 1), '1.5'];
        yield 'callback' => [new Assert\Choice(callback: [Color::class, 'names']), 'Red'];
        yield 'divisor' => [new Assert\Count(divisibleBy: 2), [1, 2]];
        yield 'countable' => [new Assert\Count(min: 1), new \ArrayObject([1])];
        yield 'callable' => [new Assert\Type('callable'), 'trim'];
        yield 'class' => [new Assert\Type(Item::class), new Item('')];
        yield 'composite' => [new Assert\All([new Assert\NotBlank()]), ['x']];
        yield 'custom' => [new Accepted(), 'x'];
        yield 'subclass' => [new class extends Assert\NotNull {
            public function validatedBy(): string
            {
                return Assert\NotNullValidator::class;
            }
        }, 'x'];
        yield 'traversable' => [new Assert\Valid(), new \ArrayObject([1])];
        yield 'groups of a cascade' => [new Assert\Valid(groups: ['Default']), new Item('x')];
    }

    public function testExceptionsStayInPhp()
    {
        $validator = self::createValidator([new Assert\Valid()]);
        self::assertCount(0, self::prepare($validator, new Holder(null)));
        self::assertProof(false, $validator, new Holder('x'));
        $this->expectException(NoSuchMetadataException::class);
        $validator->validate(new Holder('x'));
    }

    public function testArraysOfObjects()
    {
        $validator = self::createValidator([new Assert\NotBlank()]);
        self::prepare($validator, [new Holder(1)]);
        self::assertProof(true, $validator, [new Holder(1), 'x', [new Holder(2)]]);
        self::assertProof(false, $validator, [new Holder(1), 'x', [new Holder('')]]);
        self::assertSame('[2][0].value', $validator->validate([new Holder(1), 'x', [new Holder('')]])->get(0)->getPropertyPath());
    }

    public function testEachPropertyIsRead()
    {
        $validator = self::createValidator([], static function (ClassMetadata $metadata) {
            if (Account::class === $metadata->getClassName()) {
                $metadata->addPropertyConstraint('id', new Assert\Positive());
                $metadata->addPropertyConstraint('name', new Assert\NotBlank());
                $metadata->addPropertyConstraint('name', new Assert\Length(max: 5));
            }
        });
        self::prepare($validator, new Account(1, 'ada'));
        self::assertProof(true, $validator, new Account(1, 'ada'));
        self::assertProof(false, $validator, new Account(0, 'ada'));
        self::assertProof(false, $validator, new Account(1, ''));
        self::assertProof(false, $validator, new Account(1, 'ada lovelace'));
        self::assertCount(2, $validator->validate(new Account(-1, 'ada lovelace')));

        $name = 'ada';
        $account = new Account(1, 'x');
        $account->bind($name);
        self::assertProof(true, $validator, $account);
        $name = '';
        self::assertProof(false, $validator, $account);
        self::assertCount(1, $validator->validate($account));
    }

    public function testChangedConstraintsAreReadAgain()
    {
        $constraint = new Assert\Length(max: 3);
        $validator = self::createValidator([$constraint]);
        self::prepare($validator, new Holder('abc'));
        self::assertProof(true, $validator, new Holder('abc'));
        $constraint->max = 2;
        self::assertProof(false, $validator, new Holder('abc'));
        self::assertCount(1, $validator->validate(new Holder('abc')));
    }

    public function testMetadataMustBeLoaded()
    {
        $validator = self::createValidator([new Assert\NotBlank()]);
        self::assertProof(false, $validator, new Holder('x'));
        self::assertCount(0, $validator->validate(new Holder('x')));
        self::assertCount(0, $validator->validate(new Holder('x')));
        self::assertProof(true, $validator, new Holder('x'));
    }

    public function testPhpAssignsTheDefaultModeOfAnAddress()
    {
        $constraint = new Assert\Email();
        $validator = self::createValidator([$constraint]);
        $validator->validate(new Holder(null));
        self::assertProof(false, $validator, new Holder('ada@example.com'));
        self::assertNull($constraint->mode);
        $validator->validate(new Holder('ada@example.com'));
        self::assertSame('html5', $constraint->mode);
    }

    public function testLastPcreErrorIsClearedByAPattern()
    {
        $validator = self::createValidator([new Assert\Email(mode: 'html5')]);
        self::prepare($validator, new Holder('ada@example.com'));
        preg_match('//u', "\xff");
        $validator->validate(new Holder(null));
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        $validator->validate(new Holder('ada@example.com'));
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }

    public function testSharedObjectsAndCycles()
    {
        $validator = self::createValidator([new Assert\Valid()]);
        $item = new Item('x');
        self::prepare($validator, new Holder([$item, $item]));
        self::assertProof(true, $validator, new Holder([$item, $item]));

        $cycle = new Holder(null);
        $cycle->value = [$item, $cycle];
        self::assertProof(true, $validator, $cycle);
        self::assertCount(0, $validator->validate($cycle));

        // Each level doubles the number of paths to the last object.
        $wide = new Holder($item);
        for ($i = 0; $i < 20; ++$i) {
            $wide = new Holder([$wide, $wide]);
        }
        self::assertProof(false, $validator, $wide);
        self::assertCount(0, $validator->validate($wide));
    }

    public function testObjectsThatRunCode()
    {
        $validator = self::createValidator([], static function (ClassMetadata $metadata) {
            match ($metadata->getClassName()) {
                Hooked::class => $metadata->addPropertyConstraint('name', new Assert\NotBlank()),
                Magic::class => $metadata->addPropertyConstraint('name', new Assert\NotBlank()),
                Account::class => $metadata->addPropertyConstraint('id', new Assert\Positive()),
                Getter::class => $metadata->addGetterConstraint('name', new Assert\NotBlank()),
                default => null,
            };
        });
        self::prepare($validator, new Account(1, 'x'));
        $lazy = (new \ReflectionClass(Account::class))->newLazyGhost(static fn (Account $account) => $account->__construct(1, 'x'));
        $proxy = (new \ReflectionClass(Account::class))->newLazyProxy(static fn () => new Account(1, 'x'));
        foreach ([new Hooked(), new Magic(), new Getter(), $lazy, $proxy] as $object) {
            self::assertCount(0, self::prepare($validator, $object));
        }
        self::assertSame(2, Hooked::$reads);
        foreach ([new Hooked(), new Magic(), new Getter(), $proxy] as $object) {
            self::assertProof(false, $validator, $object);
        }
        $lazy = (new \ReflectionClass(Account::class))->newLazyGhost(static fn (Account $account) => $account->__construct(0, 'x'));
        self::assertProof(false, $validator, $lazy);
        self::assertTrue((new \ReflectionClass(Account::class))->isUninitializedLazyObject($lazy));
        self::assertSame(2, Hooked::$reads);
    }

    public function testClassRulesStayInPhp()
    {
        $validator = self::createValidator([], static function (ClassMetadata $metadata) {
            match ($metadata->getClassName()) {
                Item::class => $metadata->addConstraint(new Assert\Callback(static fn () => null)),
                Account::class => $metadata->addPropertyConstraint('id', new Assert\Positive(groups: ['Account']))->setGroupSequence(['Account']),
                Sequence::class => $metadata->setGroupSequenceProvider(true),
                Holder::class => $metadata->addConstraint(new Assert\Traverse()),
                default => null,
            };
        });
        foreach ([new Account(1, 'x'), new Sequence()] as $object) {
            self::prepare($validator, $object);
            self::assertProof(false, $validator, $object);
        }
        self::assertCount(1, $validator->validate(new Account(0, 'x')));
        self::prepare($validator, new Item('x'));
        self::assertProof(false, $validator, new Item('x'));
        self::assertCount(0, $validator->validate(new \ArrayObject()));
        self::assertProof(false, $validator, new \ArrayObject());
    }

    public function testOtherArgumentsStayInPhp()
    {
        $validator = self::createValidator([new Assert\NotBlank(groups: ['other'])]);
        self::prepare($validator, new Holder(''));
        self::assertCount(0, $validator->validate(new Holder('')));
        self::assertCount(1, $validator->validate(new Holder(''), null, 'other'));
        self::assertCount(1, $validator->validate(new Holder(''), new Assert\Type('string')));
    }

    public function testInitializersAreCalled()
    {
        $initializer = new class implements ObjectInitializerInterface {
            public int $calls = 0;

            public function initialize(object $object): void
            {
                ++$this->calls;
            }
        };
        $validator = Validation::createValidatorBuilder()->setMetadataFactory(self::createMetadata([new Assert\NotBlank()]))->addObjectInitializer($initializer)->getValidator();
        self::prepare($validator, new Holder('x'));
        self::assertProof(false, $validator, new Holder('x'));
        $validator->validate(new Holder('x'));
        self::assertSame(3, $initializer->calls);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheInitializerOfDoctrineRunsBeforeTheLastCheck()
    {
        if (!interface_exists(\Doctrine\Persistence\ManagerRegistry::class)) {
            eval('namespace Doctrine\Persistence; interface ManagerRegistry {}');
            $registry = new class implements \Doctrine\Persistence\ManagerRegistry {
                public array $objects = [];
                public ?\Closure $change = null;

                public function getManagerForClass(string $class): ?object
                {
                    return Item::class === $class ? null : $this;
                }

                public function initializeObject(object $object): void
                {
                    $this->objects[] = $object;
                    ($this->change ?? static fn () => null)($object);
                }
            };
        } else {
            self::markTestSkipped('This test needs its own registry.');
        }
        $validator = Validation::createValidatorBuilder()->setMetadataFactory(self::createMetadata([new Assert\NotNull(), new Assert\Valid()]))->addObjectInitializer(new DoctrineInitializer($registry))->getValidator();
        self::prepare($validator, new Holder(new Item('x')));

        $child = new Holder(new Item('x'));
        $parent = new Holder([$child, $child]);
        $registry->objects = [];
        self::assertSame([$parent, $child, $child->value], \extension_loaded('symfony_rust') ? symfony_rust_validates($validator, $parent, null) : [$parent, $child, $child->value]);
        self::assertSame([], $registry->objects);
        self::assertCount(0, $validator->validate($parent));
        self::assertSame([$parent, $child], $registry->objects);

        $registry->change = static function (Holder $holder) use ($child) {
            if ($holder === $child) {
                $holder->value = null;
            }
        };
        self::assertCount(1, $validator->validate($parent));

        // The initializer attaches an object that also needs an initialization.
        $parent = new Holder(new Item('x'));
        $child = new Holder(new Item('x'));
        $registry->change = static function (Holder $holder) use ($parent, $child) {
            $holder->value = $holder === $parent ? $child : null;
        };
        self::assertCount(1, $validator->validate($parent));

        eval('namespace Doctrine\Persistence; interface Proxy {}');
        $proxy = new class('x') extends Item implements \Doctrine\Persistence\Proxy {};
        $registry->change = null;
        self::prepare($validator, new Holder($proxy));
        self::assertProof(false, $validator, new Holder($proxy));
    }

    public function testReplacedValidatorsAreCalled()
    {
        $replacement = new class extends Assert\NotBlankValidator {
            public function validate(mixed $value, Constraint $constraint): void
            {
                $this->context->addViolation('replaced');
            }
        };
        $container = new class($replacement) implements ContainerInterface {
            public function __construct(private object $validator)
            {
            }

            public function has(string $id): bool
            {
                return Assert\NotBlankValidator::class === $id;
            }

            public function get(string $id): object
            {
                return $this->validator;
            }
        };
        foreach ([new ConstraintValidatorFactory([Assert\NotBlankValidator::class => $replacement]), new ContainerConstraintValidatorFactory($container)] as $factory) {
            $validator = Validation::createValidatorBuilder()->setMetadataFactory(self::createMetadata([new Assert\NotBlank(), new Assert\NotNull()]))->setConstraintValidatorFactory($factory)->getValidator();
            self::prepare($validator, new Holder('x'));
            self::assertProof(false, $validator, new Holder('x'));
            self::assertSame('replaced', $validator->validate(new Holder('x'))->get(0)->getMessage());
        }
    }

    public function testServicesOfAnApplication()
    {
        $container = new class implements ContainerInterface {
            public function has(string $id): bool
            {
                return Assert\NotBlankValidator::class === $id;
            }

            public function get(string $id): object
            {
                return new Assert\NotBlankValidator();
            }
        };
        $validator = Validation::createValidatorBuilder()
            ->addLoader(self::createLoader([new Assert\NotBlank(), new Assert\NotNull()]))
            ->setSharedMetadataKey('12')
            ->setConstraintValidatorFactory(new ContainerConstraintValidatorFactory($container))
            ->getValidator();
        self::prepare($validator, new Holder('x'));
        self::assertProof(true, $validator, new Holder('x'));
        self::assertProof(false, $validator, new Holder(''));
        self::assertCount(1, $validator->validate(new Holder('')));
    }

    public function testInheritedValidatorsStayInPhp()
    {
        $translator = new class implements TranslatorInterface {
            use TranslatorTrait;
        };
        $validator = new class(new ExecutionContextFactory($translator), self::createMetadata([new Assert\NotBlank()]), new ConstraintValidatorFactory()) extends RecursiveValidator {
        };
        self::prepare($validator, new Holder('x'));
        self::assertProof(false, $validator, new Holder('x'));
        self::assertCount(0, $validator->validate(new Holder('x')));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFunctionsOfTheNamespaceAreCalled()
    {
        $validator = self::createValidator([new Assert\Length(max: 3)]);
        self::assertCount(0, $validator->validate(new Holder(null)));
        eval('namespace Symfony\Component\Validator\Constraints; function mb_strlen(...$arguments) { return 100; }');
        self::assertCount(1, $validator->validate(new Holder('x')));
        self::assertCount(1, $validator->validate(new Holder('x')));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFunctionsStayBoundAfterTheirFirstCall()
    {
        $validator = self::createValidator([new Assert\Length(max: 3)]);
        self::assertCount(0, $validator->validate(new Holder(null)));
        self::assertCount(0, $validator->validate(new Holder('x')));
        eval('namespace Symfony\Component\Validator\Constraints; function mb_strlen(...$arguments) { return 100; }');
        self::assertCount(0, $validator->validate(new Holder('x')));
    }

    /** Both backends must have the same number of assertions. */
    private static function assertProof(bool $expected, ValidatorInterface $validator, mixed $value): void
    {
        self::assertSame($expected, \extension_loaded('symfony_rust') ? symfony_rust_validates($validator, $value, null) : $expected);
    }

    /** PHP handles the first use of each class and each function of a request. */
    private static function prepare(ValidatorInterface $validator, mixed $value): ConstraintViolationListInterface
    {
        $validator->validate($value);

        return $validator->validate($value);
    }

    private static function createValidator(array $constraints, ?\Closure $load = null): ValidatorInterface
    {
        return Validation::createValidatorBuilder()->setMetadataFactory(self::createMetadata($constraints, $load))->getValidator();
    }

    private static function createMetadata(array $constraints, ?\Closure $load = null): LazyLoadingMetadataFactory
    {
        return new LazyLoadingMetadataFactory(self::createLoader($constraints, $load));
    }

    private static function createLoader(array $constraints, ?\Closure $load = null): LoaderInterface
    {
        return new class($constraints, $load) implements LoaderInterface {
            public function __construct(private array $constraints, private ?\Closure $load)
            {
            }

            public function loadClassMetadata(ClassMetadata $metadata): bool
            {
                if ($this->load) {
                    ($this->load)($metadata);
                } elseif (Holder::class === $metadata->getClassName()) {
                    $metadata->addPropertyConstraints('value', $this->constraints);
                } elseif (Item::class === $metadata->getClassName()) {
                    $metadata->addPropertyConstraint('name', new Assert\NotBlank());
                }

                return true;
            }
        };
    }
}

class Holder
{
    public function __construct(public mixed $value)
    {
    }
}

class Item
{
    public function __construct(protected readonly string $name)
    {
    }
}

class Account
{
    public function __construct(private int $id, private string $name)
    {
    }

    public function bind(string &$name): void
    {
        $this->name = &$name;
    }
}

class Hooked
{
    public static int $reads = 0;

    public string $name {
        get {
            ++self::$reads;

            return 'x';
        }
    }
}

class Magic
{
    public string $name;

    public function __construct()
    {
        unset($this->name);
    }

    public function __get(string $name): string
    {
        return 'x';
    }
}

class Getter
{
    public function getName(): string
    {
        return 'x';
    }
}

class Sequence implements GroupSequenceProviderInterface
{
    public function getGroupSequence(): array
    {
        return ['Sequence'];
    }
}

class Text
{
    public function __toString(): string
    {
        return 'x';
    }
}

enum Color
{
    case Red;
    case Blue;

    public static function names(): array
    {
        return ['Red', 'Blue'];
    }
}

class Accepted extends Constraint
{
}

class AcceptedValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
    }
}
