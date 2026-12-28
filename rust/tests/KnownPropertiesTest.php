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
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;
use Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory;
use Symfony\Component\Validator\Mapping\Loader\LoaderInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Rust validates some properties while PHP validates the others.
 */
final class KnownPropertiesTest extends TestCase
{
    public function testViolationsKeepTheirOrder()
    {
        $validator = self::createValidator(static function (ClassMetadata $metadata) {
            $metadata->addConstraint(new Assert\Callback(static fn ($order, $context) => $context->addViolation('class')));
            $metadata->addPropertyConstraint('currency', new Assert\Callback(static fn ($currency, $context) => $context->addViolation('seen '.\count($context->getViolations()))));
            $metadata->addGetterConstraint('ready', new Assert\IsTrue(message: 'getter'));
        });

        for ($i = 0; $i < 8; ++$i) {
            $order = new PartlyKnownOrder('', [new PartlyKnownLine('A', 1), new PartlyKnownLine('', 0)], 'EUR', null);
            self::assertSame([
                ': class',
                'email: blank',
                'lines[1].sku: blank',
                'lines[1].quantity: positive',
                'currency: seen 4',
                'ready: getter',
                'note: null',
            ], self::validate($validator, $order));
        }
    }

    public function testACustomConstraintReadsTheSameContext()
    {
        $states = [];
        $validator = self::createValidator(static function (ClassMetadata $metadata) use (&$states) {
            $metadata->addPropertyConstraint('currency', new Assert\Callback(static function ($currency, ExecutionContextInterface $context) use (&$states) {
                $order = $context->getObject();
                $key = $context->generateCacheKey($line = $order->lines[0]);
                $constraint = $context->getValidator()->getMetadataFor($line)->getPropertyMetadata('sku')[0]->getConstraints()[0];
                $states[] = [
                    $context->getPropertyPath(),
                    $context->getGroup(),
                    $context->isObjectInitialized($key),
                    $context->isGroupValidated($key, 'Default'),
                    $context->isGroupValidated($key, 'other'),
                    $context->isConstraintValidated($key.':'.$line::class.':sku', $context->generateCacheKey($constraint)."\0lines[0].sku"),
                    $context->isConstraintValidated($key.':'.$line::class.':sku', $context->generateCacheKey($constraint)."\0sku"),
                ];
                // PHP does not validate the line again.
                $context->getValidator()->inContext($context)->atPath('again')->validate($line);
            }));
        });

        for ($i = 0; $i < 8; ++$i) {
            self::assertSame(['lines[0].sku: blank'], self::validate($validator, new PartlyKnownOrder('a', [new PartlyKnownLine('', 1)], 'EUR', 1)));
        }
        self::assertSame(array_fill(0, 8, ['currency', 'Default', true, true, false, true, false]), $states);
    }

    public function testAKeptContextDescribesTheLastConstraint()
    {
        $kept = null;
        $validator = self::createValidator(static function (ClassMetadata $metadata) use (&$kept) {
            $metadata->addConstraint(new Assert\Callback(static function ($order, $context) use (&$kept) { $kept = $context; }));
        });

        for ($i = 0; $i < 8; ++$i) {
            $line = new PartlyKnownLine('A', 1);
            self::assertSame([], self::validate($validator, new PartlyKnownOrder('a', [$line], 'EUR', 1)));
            self::assertInstanceOf(Assert\NotNull::class, $kept->getConstraint());
            self::assertTrue($kept->isGroupValidated($kept->generateCacheKey($line), 'Default'));
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('getEffects')]
    public function testAConstraintChangesWhatFollows(\Closure $callback, array $expected)
    {
        $validator = self::createValidator(static fn (ClassMetadata $metadata) => $metadata->addConstraint(new Assert\Callback($callback)));

        for ($i = 0; $i < 8; ++$i) {
            self::assertSame($expected, self::validate($validator, new PartlyKnownOrder('a', [new PartlyKnownLine('', 1)], 'EUR', 1)));
        }
    }

    public static function getEffects(): iterable
    {
        yield 'another value' => [static function ($order) { $order->email = ''; }, ['email: blank', 'lines[0].sku: blank']];
        yield 'no lines' => [static function ($order) { $order->lines = []; }, []];
        yield 'a property that is already validated' => [static function ($order, $context) {
            $order->email = '';
            $context->getValidator()->inContext($context)->validateProperty($order, 'email');
            $order->note = null;
        }, ['email: blank', 'lines[0].sku: blank', 'note: null']];
        yield 'a line that is already validated' => [static function ($order, $context) {
            $context->getValidator()->inContext($context)->atPath('first')->validate($order->lines[0]);
        }, ['first.sku: blank']];
        yield 'a line that is already validated in another group' => [static function ($order, $context) {
            $context->getValidator()->inContext($context)->atPath('first')->validate($order->lines[0], null, 'other');
        }, ['lines[0].sku: blank']];
    }

    public function testAnExceptionStopsTheValidation()
    {
        $validator = self::createValidator(static fn (ClassMetadata $metadata) => $metadata->addPropertyConstraint('currency', new Assert\Callback(static fn () => throw new \DomainException('Stop.'))));

        for ($i = 0; $i < 8; ++$i) {
            try {
                $validator->validate(new PartlyKnownOrder('', [], 'EUR', null));
                self::fail('The exception is missing.');
            } catch (\DomainException $e) {
                self::assertSame('Stop.', $e->getMessage());
            }
        }
    }

    public function testLinesWithACustomConstraint()
    {
        $validator = self::createValidator(static fn () => null, static fn (ClassMetadata $metadata) => $metadata->addConstraint(new Assert\Callback(static fn ($line, $context) => $line->quantity > 5 && $context->addViolation('stock'))));

        for ($i = 0; $i < 8; ++$i) {
            $lines = [new PartlyKnownLine('A', 9), 'k' => new PartlyKnownLine('', 0), new PartlyKnownLine('', 6)];
            $lines[] = $lines['k'];
            self::assertSame([
                'lines[0]: stock',
                'lines[k].sku: blank',
                'lines[k].quantity: positive',
                'lines[1]: stock',
                'lines[1].sku: blank',
            ], self::validate($validator, new PartlyKnownOrder('a', $lines, 'EUR', 1)));
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('getCollections')]
    public function testExplicitConstraints(Constraint|array $constraints, mixed $value, array $expected, ?string $group = null)
    {
        $validator = Validation::createValidator();

        for ($i = 0; $i < 4; ++$i) {
            self::assertSame($expected, self::validate($validator, $value, $constraints, $group));
        }
    }

    public static function getCollections(): iterable
    {
        $blank = new Assert\NotBlank(message: 'blank');
        $email = new Assert\Optional([new Assert\Email(message: 'email', mode: 'html5')]);
        $user = new Assert\Collection(['name' => $blank, 'email' => $email], extraFieldsMessage: 'extra {{ field }}', missingFieldsMessage: 'missing {{ field }}');

        yield 'valid' => [$user, ['name' => 'Ada'], []];
        yield 'null' => [$user, null, []];
        yield 'missing' => [$user, ['email' => 'x'], ['[name]: missing "name"', '[email]: email']];
        yield 'extra' => [$user, ['name' => '', 'b' => 1, 7 => new \stdClass()], ['[name]: blank', '[b]: extra "b"', '[7]: extra 7']];
        yield 'null is present' => [$user, ['name' => null], ['[name]: blank']];
        yield 'extra fields are allowed' => [new Assert\Collection(['name' => $blank], allowExtraFields: true), ['name' => 'Ada', 'b' => 1], []];
        yield 'missing fields are allowed' => [new Assert\Collection(['name' => $blank], allowMissingFields: true), [], []];
        yield 'numeric keys' => [new Assert\Collection([[$blank], '01' => $blank], missingFieldsMessage: 'missing {{ field }}'), ['', 5], ['[0]: blank', '[01]: missing "01"', '[1]: This field was not expected.']];
        yield 'rows' => [[new Assert\Count(min: 1), new Assert\All([$user])], array_fill(0, 2, ['email' => '@']), ['[0][name]: missing "name"', '[0][email]: email', '[1][name]: missing "name"', '[1][email]: email']];
        yield 'lists of shared rows' => [new Assert\All([new Assert\Collection(['tags' => new Assert\All([$blank])])]), array_fill(0, 2, ['tags' => ['a', '']]), ['[0][tags][1]: blank', '[1][tags][1]: blank']];
        yield 'another group' => [new Assert\Collection(['a' => new Assert\Required([new Assert\NotNull(groups: ['Default'], message: 'null'), new Assert\NotBlank(groups: ['other'], message: 'blank')])], ['Default', 'other']), ['a' => null], ['[a]: blank'], 'other'];
        yield 'object in a field' => [new Assert\Collection(['a' => $blank, 'b' => new Assert\Type(\stdClass::class)]), ['a' => '', 'b' => new \stdClass()], ['[a]: blank']];
        foreach ([0, 20, 39] as $row) {
            $rows = array_fill(0, 40, ['name' => 'Ada']);
            yield 'long list, row '.$row => [new Assert\All([$user]), [$row => ['name' => '']] + $rows, ["[$row][name]: blank"]];
            yield 'long list, object in row '.$row => [new Assert\All([$user]), [$row => ['name' => new \stdClass()]] + $rows, []];
        }
        yield 'unknown constraint' => [new Assert\Collection(['a' => $blank, 'b' => new Assert\Callback(static fn ($value, $context) => $context->addViolation('callback'))]), ['a' => '', 'b' => 'x'], ['[a]: blank', '[b]: callback']];
        yield 'not an array' => [$user, 'x', [': This value should be of type array|(Traversable&ArrayAccess).']];
    }

    private static function createValidator(\Closure $configureOrder, ?\Closure $configureLine = null): ValidatorInterface
    {
        $loader = new class($configureOrder, $configureLine) implements LoaderInterface {
            public function __construct(private \Closure $order, private ?\Closure $line)
            {
            }

            public function loadClassMetadata(ClassMetadata $metadata): bool
            {
                if (PartlyKnownLine::class === $metadata->getClassName()) {
                    $metadata->addPropertyConstraint('sku', new Assert\NotBlank(message: 'blank'));
                    $metadata->addPropertyConstraint('quantity', new Assert\Positive(message: 'positive'));
                    $this->line && ($this->line)($metadata);
                } else {
                    $metadata->addPropertyConstraint('email', new Assert\NotBlank(message: 'blank'));
                    $metadata->addPropertyConstraint('lines', new Assert\Valid());
                    ($this->order)($metadata);
                    $metadata->addPropertyConstraint('note', new Assert\NotNull(message: 'null'));
                }

                return true;
            }
        };

        return Validation::createValidatorBuilder()->setMetadataFactory(new LazyLoadingMetadataFactory($loader))->getValidator();
    }

    /**
     * @return list<string>
     */
    private static function validate(ValidatorInterface $validator, mixed $value, Constraint|array|null $constraints = null, ?string $group = null): array
    {
        return array_map(static fn ($violation) => $violation->getPropertyPath().': '.$violation->getMessage(), iterator_to_array($validator->validate($value, $constraints, $group), false));
    }
}

class PartlyKnownOrder
{
    public function __construct(
        public ?string $email,
        public array $lines,
        public string $currency,
        public ?int $note,
    ) {
    }

    public function isReady(): bool
    {
        return false;
    }
}

class PartlyKnownLine
{
    public function __construct(
        public string $sku,
        public int $quantity,
    ) {
    }
}
