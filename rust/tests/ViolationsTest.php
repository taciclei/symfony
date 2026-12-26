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
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Translation\DependencyInjection\Translator as ServiceTranslator;
use Symfony\Component\Translation\Formatter\MessageFormatter;
use Symfony\Component\Translation\Formatter\MessageFormatterInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\ObjectInitializerInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Contracts\Translation\TranslatorTrait;

final class ViolationsTest extends TestCase
{
    public function testViolationsKeepTheirOrder()
    {
        $validator = self::createValidator();
        $order = new BrokenOrder('ada', [new BrokenLine('A', 1), new BrokenLine('', 0), new BrokenLine('B', 2), new BrokenLine('C', -1)], str_repeat('x', 9));
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['email', 'lines[1].sku', 'lines[1].quantity', 'lines[3].quantity', 'note'], self::paths($validator, $order));
            self::assertSame(['[1][0].lines[0].sku'], self::paths($validator, [new BrokenOrder('a@b.co', []), [new BrokenOrder('a@b.co', [new BrokenLine('', 1)])]]));
            self::assertSame([], self::paths($validator, new BrokenOrder('a@b.co', [new BrokenLine('A', 1)])));
        }
    }

    #[DataProvider('getViolations')]
    public function testRustDescribesTheSameViolation(Constraint $constraint, mixed $value, string $code)
    {
        $validator = self::createValidator();
        $validator->getMetadataFor(BrokenValue::class)->addPropertyConstraint('value', $constraint);
        $object = new BrokenValue($value);
        // PHP handles the first use of each class and each function of a request.
        for ($i = 0; $i < 3; ++$i) {
            self::assertSameViolations($validator, $object);
        }
        self::assertDescribed(true, $validator, $object);
        self::assertSame([$code], array_map(static fn ($violation) => $violation->getCode(), iterator_to_array($validator->validate($object))));
    }

    public static function getViolations(): iterable
    {
        yield 'null is blank' => [new Assert\NotBlank(), null, Assert\NotBlank::IS_BLANK_ERROR];
        yield 'false is blank' => [new Assert\NotBlank(), false, Assert\NotBlank::IS_BLANK_ERROR];
        yield 'empty text is blank' => [new Assert\NotBlank(message: 'Vide : {{ value }}'), '', Assert\NotBlank::IS_BLANK_ERROR];
        yield 'empty array is blank' => [new Assert\NotBlank(), [], Assert\NotBlank::IS_BLANK_ERROR];
        yield 'null' => [new Assert\NotNull(), null, Assert\NotNull::IS_NULL_ERROR];
        yield 'too long' => [new Assert\Length(max: 1), 'éé', Assert\Length::TOO_LONG_ERROR];
        yield 'too long with a minimum' => [new Assert\Length(min: 1, max: 2), 'ééé', Assert\Length::TOO_LONG_ERROR];
        yield 'too short' => [new Assert\Length(min: 2), 'é', Assert\Length::TOO_SHORT_ERROR];
        yield 'too short with a maximum' => [new Assert\Length(min: 2, max: 3), '', Assert\Length::TOO_SHORT_ERROR];
        yield 'long for an exact length' => [new Assert\Length(exactly: 2), 'abc', Assert\Length::NOT_EQUAL_LENGTH_ERROR];
        yield 'short for an exact length' => [new Assert\Length(exactly: 2), 'a', Assert\Length::NOT_EQUAL_LENGTH_ERROR];
        yield 'too many bytes' => [new Assert\Length(max: 3, countUnit: Assert\Length::COUNT_BYTES), 'éé', Assert\Length::TOO_LONG_ERROR];
        yield 'not UTF-8' => [new Assert\Length(max: 3), "\xff", Assert\Length::INVALID_CHARACTERS_ERROR];
        yield 'very long text' => [new Assert\Length(max: 3), str_repeat('é', 5000), Assert\Length::TOO_LONG_ERROR];
        yield 'address' => [new Assert\Email(mode: 'html5'), 'ada@localhost', Assert\Email::INVALID_FORMAT_ERROR];
        yield 'address without a domain' => [new Assert\Email(mode: 'html5-allow-no-tld'), 'ada@', Assert\Email::INVALID_FORMAT_ERROR];
        yield 'greater' => [new Assert\GreaterThan(5), 5, Assert\GreaterThan::TOO_LOW_ERROR];
        yield 'positive' => [new Assert\Positive(), -1, Assert\GreaterThan::TOO_LOW_ERROR];
        yield 'greater or equal' => [new Assert\GreaterThanOrEqual(1.5), 1, Assert\GreaterThanOrEqual::TOO_LOW_ERROR];
        yield 'less with a text' => [new Assert\LessThan(5), '7.50', Assert\LessThan::TOO_HIGH_ERROR];
        yield 'less or equal with large floats' => [new Assert\LessThanOrEqual(1.0E+25), 9.2233720368547758E+30, Assert\LessThanOrEqual::TOO_HIGH_ERROR];
        yield 'infinite' => [new Assert\Negative(), \INF, Assert\LessThan::TOO_HIGH_ERROR];
        yield 'not in range' => [new Assert\Range(min: 1, max: 2.5), 3, Assert\Range::NOT_IN_RANGE_ERROR];
        yield 'below a range' => [new Assert\Range(min: 1), '-1', Assert\Range::TOO_LOW_ERROR];
        yield 'above a range' => [new Assert\Range(max: 1), 1.1, Assert\Range::TOO_HIGH_ERROR];
        yield 'choice' => [new Assert\Choice(choices: ['a', 1, 0.1, 1.0E+25, true, null, [], BrokenSuit::Hearts, new \stdClass()]), 'b', Assert\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'enumeration' => [new Assert\Choice(choices: [BrokenSuit::Hearts]), BrokenSuit::Spades, Assert\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'excluded choice' => [new Assert\Choice(choices: ['a'], match: false), 'a', Assert\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'multiple choice' => [new Assert\Choice(choices: ['a', 'b'], multiple: true, min: 5), ['a', 'c', 'd'], Assert\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'few choices' => [new Assert\Choice(choices: ['a', 'b'], multiple: true, min: 2), ['a'], Assert\Choice::TOO_FEW_ERROR];
        yield 'many choices' => [new Assert\Choice(choices: ['a', 'b'], multiple: true, max: 1), ['a', 'b'], Assert\Choice::TOO_MANY_ERROR];
        yield 'few and many choices' => [new Assert\Choice(choices: ['a', 'b'], multiple: true, min: 3, max: 1), ['a', 'b'], Assert\Choice::TOO_FEW_ERROR];
        yield 'too few' => [new Assert\Count(min: 1, max: 3), [], Assert\Count::TOO_FEW_ERROR];
        yield 'too many' => [new Assert\Count(max: 1), [1, 2], Assert\Count::TOO_MANY_ERROR];
        yield 'exact count' => [new Assert\Count(exactly: 1), [1, 2], Assert\Count::NOT_EQUAL_COUNT_ERROR];
        yield 'type' => [new Assert\Type('int'), 'a', Assert\Type::INVALID_TYPE_ERROR];
        yield 'types' => [new Assert\Type(['string', 'bool']), 1.5, Assert\Type::INVALID_TYPE_ERROR];
        yield 'type of an object' => [new Assert\Type('string'), new \stdClass(), Assert\Type::INVALID_TYPE_ERROR];
        yield 'type of an enumeration' => [new Assert\Type('array'), BrokenSuit::Spades, Assert\Type::INVALID_TYPE_ERROR];
        yield 'list' => [new Assert\Type('list'), 'a', Assert\Type::INVALID_TYPE_ERROR];
        yield 'pattern' => [new Assert\Regex('/^a/'), 'b', Assert\Regex::REGEX_FAILED_ERROR];
        yield 'float choice' => [new Assert\Choice(choices: [1.5, 2]), 2.5, Assert\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'null in a multiple choice' => [new Assert\Choice(choices: ['a', 1.5], multiple: true), ['a', 1.5, null], Assert\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'array in a multiple choice' => [new Assert\Choice(choices: ['a', null], multiple: true), ['a', null, []], Assert\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'pattern with an error' => [new Assert\Regex('/^a/u'), "\xff", Assert\Regex::REGEX_FAILED_ERROR];
        yield 'excluded pattern with an error' => [new Assert\Regex('/^a/u', match: false), "\xff", Assert\Regex::REGEX_FAILED_ERROR];
        yield 'excluded pattern' => [new Assert\Regex('/^a/', match: false), 'a', Assert\Regex::REGEX_FAILED_ERROR];
        yield 'constraint with a payload' => [new Assert\NotNull(message: 'Non', payload: ['severity' => 1]), null, Assert\NotNull::IS_NULL_ERROR];
    }

    #[DataProvider('getUncertainValues')]
    public function testPhpKeepsUncertainValues(Constraint $constraint, mixed $value)
    {
        $validator = self::createValidator();
        $validator->getMetadataFor(BrokenValue::class)->addPropertyConstraint('value', $constraint);
        $object = new BrokenValue($value);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSameViolations($validator, $object);
        }
        self::assertDescribed(false, $validator, $object);
    }

    public static function getUncertainValues(): iterable
    {
        yield 'not a number' => [new Assert\Range(min: 1), 'a'];
        yield 'digits of a float' => [new Assert\Range(min: 1), '0.5'];
        yield 'wrong type for a length' => [new Assert\Length(max: 3), []];
        yield 'wrong type for a choice' => [new Assert\Choice(choices: ['a'], multiple: true), 'a'];
        yield 'array among arrays' => [new Assert\Choice(choices: ['a', [1]], multiple: true), ['a', [2]]];
        yield 'resource' => [new Assert\Type('string'), \STDIN];
        yield 'countable object' => [new Assert\Count(min: 1), new \ArrayObject()];
        yield 'class' => [new Assert\Type(\Countable::class), new \stdClass()];
        yield 'class with the name of a type' => [new Assert\Type('number'), new \stdClass()];
        yield 'date' => [new Assert\GreaterThan('2030-01-01'), new \DateTimeImmutable('2020-01-01')];
        yield 'very long address' => [new Assert\Email(mode: 'html5'), str_repeat('a', 1000).'@b'];
    }

    public function testMessagesAreTranslated()
    {
        $translator = new Translator('fr');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['{{ limit }} max' => '{0}rien|{1}un seul pour {{ value }}|]1,Inf[au plus {{ limit }} pour {{ value }}'], 'fr', 'erreurs');
        foreach (['erreurs', null, false] as $domain) {
            $validator = self::createValidator(null, $translator, $domain);
            $validator->getMetadataFor(BrokenValue::class)->addPropertyConstraint('value', new Assert\Length(max: 2, maxMessage: '{{ limit }} max'));
            for ($i = 0; $i < 3; ++$i) {
                self::assertSameViolations($validator, new BrokenValue('abc'));
            }
            self::assertDescribed(true, $validator, new BrokenValue('abc'));
            self::assertSame('erreurs' === $domain ? 'au plus 2 pour "abc"' : '2 max', $validator->validate(new BrokenValue('abc'))[0]->getMessage());
        }
    }

    public function testAnotherTranslatorCanChangeTheObjects()
    {
        $order = new BrokenOrder('ada', [new BrokenLine('A', 1)]);
        $translator = new class($order) implements TranslatorInterface {
            use TranslatorTrait { trans as private translate; }

            public function __construct(private BrokenOrder $order)
            {
            }

            public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                $this->order->lines[0]->sku = '';

                return $this->translate($id, $parameters, $domain, $locale);
            }
        };
        $validator = self::createValidator(null, $translator);
        for ($i = 0; $i < 4; ++$i) {
            $order->lines[0]->sku = 'A';
            self::assertSame(['email', 'lines[0].sku'], self::paths($validator, $order));
        }
        self::assertDescribed(false, $validator, $order);
    }

    public function testAConstraintOfTwoGroupsIsReportedOnce()
    {
        $validator = self::createValidator();
        $shared = new Assert\NotBlank(groups: ['A', 'B']);
        $validator->getMetadataFor(BrokenValue::class)
            ->addPropertyConstraint('value', $shared)
            ->addPropertyConstraint('other', $shared);
        foreach ([['A'], ['A', 'B'], ['B', 'A', 'B'], 'B'] as $groups) {
            for ($i = 0; $i < 3; ++$i) {
                self::assertSameViolations($validator, new BrokenValue(''), $groups);
                self::assertCount(2, $validator->validate(new BrokenValue(''), null, $groups));
            }
            self::assertDescribed(true, $validator, new BrokenValue(''), $groups);
        }
    }

    public function testANestedObjectOfTheSameClassBreaksTheSameConstraint()
    {
        $validator = self::createValidator();
        $tree = static fn (BrokenTree ...$children) => new BrokenTree($children);
        $object = $tree($tree($tree()));
        for ($i = 0; $i < 3; ++$i) {
            self::assertSameViolations($validator, $object);
            self::assertSame(['children[0].children[0].children', 'children[0].children', 'children'], self::paths($validator, $object));
        }
        self::assertDescribed(true, $validator, $object);
    }

    public function testChoicesThatAreReferences()
    {
        $choices = ['a', 'b'];
        foreach ($choices as &$choice) {
        }
        $validator = self::createValidator();
        $validator->getMetadataFor(BrokenValue::class)->addPropertyConstraint('value', new Assert\Choice(choices: $choices));
        for ($i = 0; $i < 4; ++$i) {
            self::assertCount(1, $validator->validate(new BrokenValue('c')));
            // PHP adds quotes to the original choice each time.
            self::assertSame(str_repeat('"', $i + 1).'b'.str_repeat('"', $i + 1), $choice);
        }
    }

    public function testTheLastPatternDecidesTheError()
    {
        $validator = self::createValidator();
        $metadata = $validator->getMetadataFor(BrokenValue::class);
        $metadata->addPropertyConstraint('value', new Assert\Regex('/^a/u'));
        $metadata->addPropertyConstraint('other', new Assert\Email(mode: 'html5'));
        $object = new BrokenValue("\xff");
        foreach (['' => \PREG_BAD_UTF8_ERROR, 'ada' => \PREG_NO_ERROR] as $address => $error) {
            $object->other = $address;
            for ($i = 0; $i < 4; ++$i) {
                self::assertCount('' === $address ? 1 : 2, $validator->validate($object));
                self::assertSame($error, preg_last_error());
            }
            self::assertDescribed(true, $validator, $object);
        }
    }

    public function testAnotherFormatterCanChangeTheObjects()
    {
        $object = new BrokenValue('');
        $formatter = new class($object) implements MessageFormatterInterface {
            public function __construct(private BrokenValue $object)
            {
            }

            public function format(string $message, string $locale, array $parameters = []): string
            {
                $this->object->other = 'changed';

                return $message;
            }
        };
        $validator = self::createValidator(null, new Translator('en', $formatter));
        $validator->getMetadataFor(BrokenValue::class)
            ->addPropertyConstraint('value', new Assert\NotBlank())
            ->addPropertyConstraint('other', new Assert\NotBlank());
        for ($i = 0; $i < 4; ++$i) {
            $object->other = '';
            self::assertSame(['value'], self::paths($validator, $object));
        }
        self::assertDescribed(false, $validator, $object);
    }

    public function testTheTranslatorOfApplications()
    {
        $translator = new ServiceTranslator(new Container(), new MessageFormatter(new IdentityTranslator()), 'en');
        $validator = self::createValidator(null, $translator);
        $order = new BrokenOrder('ada', []);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSameViolations($validator, $order);
        }
        self::assertDescribed(true, $validator, $order);
    }

    public function testRustTriesAgainAfterManyRefusals()
    {
        $validator = self::createValidator();
        $validator->getMetadataFor(BrokenValue::class)->addPropertyConstraint('value', new Assert\GreaterThan('2020-01-01'));
        $valid = new BrokenValue(new \DateTimeImmutable('2030-01-01'));
        for ($i = 0; $i < 200; ++$i) {
            self::assertCount(0, $validator->validate($valid));
        }
        $answers = 0;
        for ($i = 0; $i < 200; ++$i) {
            self::assertCount(0, $validator->validate(new BrokenValue(null)));
            $answers += (int) (\extension_loaded('symfony_rust') ? symfony_rust_violations($validator, new BrokenValue(null), null) : true);
        }
        self::assertGreaterThan(100, $answers);
    }

    public function testTheRootAndTheInvalidValuesAreTheOriginalOnes()
    {
        $validator = self::createValidator();
        $order = new BrokenOrder('ada', [new BrokenLine(null, 1)]);
        for ($i = 0; $i < 4; ++$i) {
            $violations = $validator->validate($order);
            self::assertSame($order, $violations[1]->getRoot());
            self::assertNull($violations[1]->getInvalidValue());
            self::assertSame('ada', $violations[0]->getInvalidValue());
            self::assertInstanceOf(Assert\Email::class, $violations[0]->getConstraint());
        }
    }

    public function testAConstraintSeesAndChangesTheCurrentState()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            // The callback on the first property empties the second one.
            $changing = new BrokenChange('go', 'full');
            self::assertSame(['second'], self::paths($validator, $changing));
            self::assertSame(['first'], $changing->paths);
            self::assertSame([], self::paths($validator, new BrokenChange('stay', 'full')));
        }
    }

    public function testAnObjectIsValidatedOnlyOnce()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            $shared = new BrokenLine('A', 1);
            $change = new BrokenAction(static function () use ($shared) { $shared->sku = ''; });
            self::assertSame([], self::paths($validator, [$shared, $change, $shared]));
            self::assertSame(['[0].sku'], self::paths($validator, [$shared, $change, $shared]));
        }
    }

    public function testAConstraintIsValidatedOnlyOnceInASequence()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            $violations = $validator->validate(new BrokenSteps('x'), null, new Assert\GroupSequence(['A', 'Change', 'B']));
            self::assertCount(0, $violations);
        }
    }

    public function testACallbackSeesTheConstraintOfANestedValidation()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            $constraint = null;
            $action = new BrokenAction(static function (ExecutionContextInterface $context) use (&$constraint) {
                $context->getValidator()->inContext($context)->validate(new BrokenLine('A', 1));
                $constraint = $context->getConstraint();
            });
            self::assertSame([], self::paths($validator, $action));
            self::assertInstanceOf(Assert\Positive::class, $constraint);
        }
    }

    public function testTheObjectsOfAnIterator()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            $events = [];
            $iterator = static function () use (&$events) {
                foreach (['a', 'b'] as $name) {
                    yield $name => new BrokenTemporary($name, $events);
                    $events[] = 'after '.$name;
                }
            };
            self::assertSame([], self::paths($validator, new BrokenList($iterator())));
            self::assertSame(['after a', 'after b', 'end a', 'end b'], $events);

            $map = new \WeakMap();
            $key = new \stdClass();
            $map[$key] = new BrokenLine('A', 1);
            try {
                $validator->validate(new BrokenList($map));
                self::fail();
            } catch (\Error $e) {
                self::assertStringContainsString('could not be converted to string', $e->getMessage());
            }
        }
    }

    public function testObjectsAreConvertedToStrings()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            $line = new BrokenLine('A', 1);
            $text = new BrokenText(static function () use ($line) { $line->sku = ''; });
            self::assertSame(['[1].text'], self::paths($validator, [$line, $text, $line]));
        }
    }

    public function testTheErrorOfAPatternIsKept()
    {
        $validator = self::createValidator();
        $valid = new BrokenPattern('abc');
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['[1].text'], self::paths($validator, [$valid, new BrokenPattern("\xff"), $valid]));
            self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
            self::assertSame(['[0].text'], self::paths($validator, [new BrokenPattern("\xff"), $valid]));
            self::assertSame(\PREG_NO_ERROR, preg_last_error());
        }
    }

    public function testOnlyTheWrongConstraintsRemain()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['texts:2', 'texts:4', 'number:2'], array_map(
                static fn ($violation) => $violation->getPropertyPath().':'.$violation->getConstraint()->payload,
                iterator_to_array($validator->validate(new BrokenConstraints(['a', 'b', 'c'], 7), null, ['Default', 'more'])),
            ));
        }
    }

    public function testArraysThatContainObjectsAreCompared()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            $object = new BrokenComparison();
            $object->value = [new BrokenString(static function () use ($object) {
                $object->first = null;
                $object->last = new BrokenLine('', 1);
            })];
            self::assertSame(['value', 'last.sku', 'end'], self::paths($validator, $object));
        }
    }

    public function testPropertiesWithoutAnyValue()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['title'], self::paths($validator, new BrokenUninitialized()));
            $object = new BrokenUninitialized();
            $object->title = 'a';
            self::assertSame([], self::paths($validator, $object));
        }
    }

    public function testListsWithHolesAndKeys()
    {
        $validator = self::createValidator();
        $lines = [];
        for ($i = 0; $i < 12; ++$i) {
            $lines[] = new BrokenLine(0 === $i % 5 ? '' : 'A', 1);
        }
        unset($lines[1], $lines[7]);
        $named = [];
        foreach ($lines as $i => $line) {
            $named['k'.$i] = $line;
            $named['t'.$i] = 'text';
            $named['n'.$i] = [$line, null, new BrokenLine('B', 1)];
        }
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['[0].sku', '[5].sku', '[10].sku'], self::paths($validator, $lines));
            self::assertSame(['[k0].sku', '[k5].sku', '[k10].sku'], self::paths($validator, $named));
        }
    }

    public function testGroupSequencesStopAtTheFirstInvalidGroup()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 4; ++$i) {
            self::assertSame(['a'], self::paths($validator, new BrokenSequence('', '')));
            self::assertSame(['b'], self::paths($validator, new BrokenSequence('x', '')));
            self::assertSame([], self::paths($validator, new BrokenSequence('x', 'x')));
        }
    }

    public function testObjectsThatReferToEachOther()
    {
        $validator = self::createValidator();
        $parent = new BrokenNode('');
        for ($i = 0; $i < 100; ++$i) {
            $parent->children[] = $child = new BrokenNode(50 === $i ? '' : 'x');
            $child->parent = $parent;
        }
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['children[50].name', 'name'], self::paths($validator, $parent));
        }
    }

    public function testTheFirstReadOfAPropertyInitializesALazyObject()
    {
        foreach ([BrokenLine::class, BrokenChild::class] as $class) {
            $validator = self::createValidator();
            $loaded = 0;
            $lazy = static function () use (&$loaded, $class) {
                return (new \ReflectionClass($class))->newLazyGhost(static function (object $object) use (&$loaded) {
                    ++$loaded;
                    $object->__construct('A', 1);
                });
            };
            $wrong = new $class('', 1);
            // PHP reads "sku" first from an ordinary object. Before PHP 8.5.14, it
            // then no longer initializes a lazy one for this property.
            $forgets = self::forgetsLazyObjects();
            self::assertSame($forgets ? ['[0].sku', '[2].sku'] : ['[0].sku'], self::paths($validator, [$wrong, new $class('A', 1), $lazy()]), $class);
            self::assertSame($forgets ? 0 : 1, $loaded);
            $loaded = 0;
            self::assertSame([], self::paths(self::createValidator(), [$lazy(), new $class('A', 1)]), $class);
            self::assertSame(1, $loaded);
        }
    }

    public function testAnInheritedPropertyIsNotReadWhenItsMetadataIsLoaded()
    {
        $validator = self::createValidator();
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(['[1].sku'], self::paths($validator, [new BrokenLine('A', 1), new BrokenLine('', 1)]));
        }
        // This creates the reflection of the inherited properties.
        $validator->getMetadataFor(BrokenChild::class);
        $loaded = 0;
        $lazy = (new \ReflectionClass(BrokenChild::class))->newLazyGhost(static function (object $object) use (&$loaded) {
            ++$loaded;
            $object->__construct('A', 1);
        });
        $forgets = self::forgetsLazyObjects();
        self::assertSame($forgets ? ['[1].sku'] : [], self::paths($validator, [new BrokenChild('A', 1), $lazy]));
        self::assertSame($forgets ? 0 : 1, $loaded);
    }

    public function testNoticesAboutEncodingsAreRepeated()
    {
        $validator = self::createValidator();
        $notices = 0;
        set_error_handler(static function (int $type, string $message) use (&$notices) {
            $notices += (int) str_contains($message, 'Base64');

            return true;
        });
        try {
            $value = new BrokenEncoding('YWRh', 'text', '');
            for ($i = 1; $i < 5; ++$i) {
                self::assertSame(['c'], self::paths($validator, $value));
                $counts[] = $notices;
            }
        } finally {
            restore_error_handler();
        }
        // Each validation checks UTF-8 after BASE64, so none is remembered.
        self::assertSame([$counts[0], 2 * $counts[0], 3 * $counts[0], 4 * $counts[0]], $counts);
        self::assertGreaterThan(0, $counts[0]);
    }

    public function testNestedObjectsAreInitialized()
    {
        $initializer = new class implements ObjectInitializerInterface {
            public array $seen = [];

            public function initialize(object $object): void
            {
                $this->seen[] = $object::class;
            }
        };
        $validator = self::createValidator($initializer);
        $order = new BrokenOrder('ada', [new BrokenLine('A', 1), new BrokenLine('B', 1)]);
        for ($i = 0; $i < 4; ++$i) {
            $initializer->seen = [];
            self::assertSame(['email'], self::paths($validator, $order));
            self::assertSame([BrokenOrder::class, BrokenLine::class, BrokenLine::class], $initializer->seen);
        }
    }

    private static function createValidator(?ObjectInitializerInterface $initializer = null, ?TranslatorInterface $translator = null, string|false|null $domain = null): ValidatorInterface
    {
        $builder = Validation::createValidatorBuilder()->enableAttributeMapping();
        if ($translator) {
            $builder->setTranslator($translator);
        }
        if (false === $domain) {
            $builder->disableTranslation();
        } elseif ($domain) {
            $builder->setTranslationDomain($domain);
        }
        if ($initializer) {
            $builder->addObjectInitializer($initializer);
        }

        return $builder->getValidator();
    }

    private static function paths(ValidatorInterface $validator, mixed $value): array
    {
        $paths = [];
        foreach ($validator->validate($value) as $violation) {
            $paths[] = $violation->getPropertyPath();
        }

        return $paths;
    }

    /** Whether this version of PHP has the bug GH-25238. */
    private static function forgetsLazyObjects(): bool
    {
        $property = new \ReflectionProperty(BrokenLine::class, 'sku');
        $property->isInitialized(new BrokenLine('A', 1));
        $lazy = (new \ReflectionClass(BrokenLine::class))->newLazyGhost(static fn (BrokenLine $line) => $line->__construct('A', 1));

        return !$property->isInitialized($lazy);
    }

    /** A contextual validator never calls Rust. */
    private static function assertSameViolations(ValidatorInterface $validator, object $value, string|array|null $groups = null): void
    {
        $expected = $validator->startContext($value)->validate($value, null, $groups)->getViolations();
        $violations = $validator->validate($value, null, $groups);
        self::assertSame(self::export($expected), self::export($violations));
        self::assertNotCount(0, $violations);
    }

    private static function export(ConstraintViolationListInterface $violations): array
    {
        return array_map(static fn ($violation) => (array) $violation, iterator_to_array($violations));
    }

    /** Both backends must have the same number of assertions. */
    private static function assertDescribed(bool $expected, ValidatorInterface $validator, object $value, string|array|null $groups = null): void
    {
        $described = $expected;
        // After refusals for the same class, Rust leaves up to 64 values to PHP.
        for ($i = 0; \extension_loaded('symfony_rust') && $i <= 64; ++$i) {
            if ($described = \is_array(symfony_rust_violations($validator, $value, null, $groups))) {
                break;
            }
        }
        self::assertSame($expected, $described);
        // The older function only refuses an invalid value.
        self::assertFalse(\extension_loaded('symfony_rust') && symfony_rust_validates($validator, $value, null, $groups));
    }
}

final class BrokenValue
{
    public mixed $other = '';

    public function __construct(public mixed $value)
    {
    }
}

enum BrokenSuit: string
{
    case Hearts = 'h';
    case Spades = 's';
}

abstract class BrokenParentTree
{
    #[Assert\Count(min: 2)]
    public array $children = [];
}

final class BrokenTree extends BrokenParentTree
{
    #[Assert\Valid]
    public array $children = [];

    public function __construct(array $children)
    {
        $this->children = $children;
    }
}

final class BrokenOrder
{
    public function __construct(
        #[Assert\NotBlank, Assert\Email]
        public string $email,
        #[Assert\Valid]
        public array $lines,
        #[Assert\Length(max: 5)]
        public ?string $note = null,
    ) {
    }
}

class BrokenLine
{
    public function __construct(
        #[Assert\NotBlank]
        public ?string $sku,
        #[Assert\Positive]
        public ?int $quantity,
    ) {
    }
}

final class BrokenChild extends BrokenLine
{
}

final class BrokenChange
{
    public array $paths = [];

    public function __construct(
        #[Assert\Callback([self::class, 'check'])]
        public string $first,
        #[Assert\NotBlank]
        public string $second,
    ) {
    }

    public static function check(string $value, ExecutionContextInterface $context): void
    {
        if ('go' === $value) {
            $context->getObject()->second = '';
            $context->getObject()->paths[] = $context->getPropertyPath();
        }
    }
}

final class BrokenAction
{
    public function __construct(private \Closure $action)
    {
    }

    #[Assert\Callback]
    public function run(ExecutionContextInterface $context): void
    {
        ($this->action)($context);
    }
}

final class BrokenPattern
{
    public function __construct(
        #[Assert\Regex('/^\w+$/u')]
        public string $text,
    ) {
    }
}

final class BrokenConstraints
{
    public function __construct(
        #[Assert\NotBlank(payload: 1), Assert\Count(max: 2, payload: 2), Assert\NotNull(payload: 3), Assert\Type('string', groups: ['more'], payload: 4)]
        public array $texts,
        #[Assert\Positive(payload: 1), Assert\LessThan(5, payload: 2), Assert\NotBlank(groups: ['more', 'Default'], payload: 3)]
        public int $number,
    ) {
    }
}

final class BrokenString
{
    public function __construct(private \Closure $action)
    {
    }

    public function __toString(): string
    {
        ($this->action)();

        return '';
    }
}

final class BrokenComparison
{
    #[Assert\Valid]
    public ?BrokenLine $first;
    #[Assert\GreaterThan(['a'])]
    public array $value = [];
    #[Assert\Valid]
    public ?BrokenLine $last = null;
    #[Assert\NotBlank]
    public string $end = '';

    public function __construct()
    {
        $this->first = new BrokenLine('A', 1);
    }
}

final class BrokenUninitialized
{
    #[Assert\NotBlank]
    public string $title = '';
    #[Assert\Length(max: 3), Assert\Email]
    public string $email;
    #[Assert\Valid]
    public BrokenLine $line;
}

final class BrokenSteps
{
    public function __construct(
        #[Assert\NotBlank(groups: ['A', 'B'])]
        public string $name,
    ) {
    }

    #[Assert\Callback(groups: ['Change'])]
    public function change(): void
    {
        $this->name = '';
    }
}

final class BrokenList
{
    public function __construct(
        #[Assert\Valid]
        public iterable $items,
        #[Assert\NotNull]
        public ?string $name = 'list',
    ) {
    }
}

final class BrokenTemporary
{
    public function __construct(
        #[Assert\NotBlank]
        public string $name,
        private array &$events,
    ) {
    }

    public function __destruct()
    {
        $this->events[] = 'end '.$this->name;
    }
}

final class BrokenText
{
    #[Assert\Length(max: 1)]
    public \Stringable $text;

    public function __construct(\Closure $action)
    {
        $this->text = new class($action) implements \Stringable {
            public function __construct(private \Closure $action)
            {
            }

            public function __toString(): string
            {
                ($this->action)();

                return 'long';
            }
        };
    }
}

#[Assert\GroupSequence(['BrokenSequence', 'Strict'])]
final class BrokenSequence
{
    public function __construct(
        #[Assert\NotBlank]
        public string $a,
        #[Assert\NotBlank(groups: ['Strict'])]
        public string $b,
    ) {
    }
}

final class BrokenNode
{
    #[Assert\Valid]
    public array $children = [];
    #[Assert\Valid]
    public ?self $parent = null;

    public function __construct(
        #[Assert\NotBlank]
        public string $name,
    ) {
    }
}

final class BrokenEncoding
{
    public function __construct(
        #[Assert\Length(max: 9, charset: 'BASE64')]
        public string $a,
        #[Assert\Length(max: 9)]
        public string $b,
        #[Assert\NotBlank]
        public string $c,
    ) {
    }
}
