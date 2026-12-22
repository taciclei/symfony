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
use Symfony\Component\DependencyInjection\Compiler\RegisterEnvVarProcessorsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class ProcessorTypesTest extends TestCase
{
    private const TAG = 'container.env_var_processor';
    private const LOCATOR = 'container.env_var_processors_locator';

    protected function tearDown(): void
    {
        DeclaredProcessorTypes::$types = [];
        DeclaredProcessorTypes::$calls = 0;
    }

    private function builder(array $types, ?ParameterBag $bag = null): ContainerBuilder
    {
        DeclaredProcessorTypes::$types = $types;
        $builder = new ContainerBuilder($bag);
        $builder->register('custom', DeclaredProcessorTypes::class)->addTag(self::TAG);

        return $builder;
    }

    public function testLastProcessorWinsWithoutMovingThePrefix()
    {
        $builder = $this->builder(['custom' => 'array|int', 'json' => 'float', 'flag' => 'bool']);
        $builder->register('other', OverridingProcessorTypes::class)->addTag(self::TAG);
        (new RegisterEnvVarProcessorsPass())->process($builder);

        $types = $builder->getParameterBag()->getProvidedTypes();
        self::assertSame(['custom', 'json', 'flag', 'new', 'base64'], array_slice(array_keys($types), 0, 5));
        self::assertSame(['int', 'bool', 'int'], $types['json']);
        self::assertSame([BackedEnum::class], $types['new']);
        self::assertSame(['bool', 'int', 'float', 'string', 'array'], $types['default']);
        $locator = $builder->get(self::LOCATOR);
        self::assertInstanceOf(OverridingProcessorTypes::class, $locator->get('json'));
        self::assertSame($locator->get('flag'), $locator->get('custom'));
        self::assertSame(1, DeclaredProcessorTypes::$calls);
    }

    public function testSparseNumericPrefixesAndRepeatedTypes()
    {
        $builder = $this->builder([1 => 'float', 9 => 'array|array', '01' => 'BackedEnum|string']);
        (new RegisterEnvVarProcessorsPass())->process($builder);
        self::assertSame([1 => ['float'], 9 => ['array', 'array'], '01' => [BackedEnum::class, 'string']], array_slice($builder->getParameterBag()->getProvidedTypes(), 0, 3, true));
    }

    public function testEmptyProcessorDoesNotCreateALocator()
    {
        $builder = $this->builder([]);
        (new RegisterEnvVarProcessorsPass())->process($builder);
        self::assertFalse($builder->has(self::LOCATOR));
        self::assertSame(['string'], $builder->getParameterBag()->getProvidedTypes()['base64']);
    }

    public function testPlainBagStillRegistersCustomServices()
    {
        $builder = $this->builder(['custom' => 'string', 'second' => 'float'], new ParameterBag());
        (new RegisterEnvVarProcessorsPass())->process($builder);
        self::assertInstanceOf(DeclaredProcessorTypes::class, $builder->get(self::LOCATOR)->get('second'));
    }

    public function testInvalidUnionLeavesExistingTypesAloneAndThePassReusable()
    {
        $builder = $this->builder(['start' => 'bool', 'bad' => 'int||wrong', 'later' => 'Wrong']);
        $bag = $builder->getParameterBag();
        $bag->setProvidedTypes(['before' => ['array']]);
        $pass = new RegisterEnvVarProcessorsPass();
        try {
            $pass->process($builder);
            self::fail('An empty type was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid type "" returned by "DeclaredProcessorTypes::getProvidedTypes()", expected one of "array", "bool", "float", "int", "string", "BackedEnum".', $e->getMessage());
        }

        self::assertFalse($builder->has(self::LOCATOR));
        self::assertSame(['before' => ['array']], $bag->getProvidedTypes());
        DeclaredProcessorTypes::$types = ['start' => 'float', 'bad' => 'int'];
        $pass->process($builder);
        self::assertSame(['int'], $bag->getProvidedTypes()['bad']);
        self::assertSame(2, DeclaredProcessorTypes::$calls);
    }

    public function testAnInvalidTypePreventsLaterConversions()
    {
        $unreachable = new class implements Stringable {
            public function __toString(): string
            {
                throw new LogicException('Unexpected string conversion.');
            }
        };
        $builder = $this->builder(['start' => 'bool', 'bad' => 'int|Int|int', 'later' => $unreachable]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid type "Int"');
        (new RegisterEnvVarProcessorsPass())->process($builder);
    }

    public function testStringConversionCanChangeALaterTypeByReference()
    {
        $choice = 'array';
        $dynamic = new class($choice) implements Stringable {
            public int $reads = 0;

            public function __construct(private string &$choice)
            {
            }

            public function __toString(): string
            {
                ++$this->reads;
                $this->choice = 'bool|int';

                return 'string';
            }
        };
        $builder = $this->builder(['first' => 'bool', 'dynamic' => $dynamic, 'later' => &$choice]);
        (new RegisterEnvVarProcessorsPass())->process($builder);

        self::assertSame(['bool', 'int'], $builder->getParameterBag()->getProvidedTypes()['later']);
        self::assertSame(1, $dynamic->reads);
    }

    public function testProvidedTypesRemainIndependentAcrossBuilders()
    {
        $bag = new class extends EnvPlaceholderParameterBag {
            public int $calls = 0;

            public function setProvidedTypes(array $providedTypes): void
            {
                ++$this->calls;
                $providedTypes['json'][] = 'string';
                $providedTypes['custom'][0] = 'int';
                parent::setProvidedTypes($providedTypes);
            }
        };
        $pass = new RegisterEnvVarProcessorsPass();
        $first = $this->builder(['custom' => 'array', 'same' => 'array'], $bag);
        $pass->process($first);
        $second = $this->builder(DeclaredProcessorTypes::$types);
        $pass->process($second);

        self::assertSame(1, $bag->calls);
        self::assertSame(['array', 'string'], $bag->getProvidedTypes()['json']);
        self::assertSame(['array'], $bag->getProvidedTypes()['same']);
        self::assertSame(['array'], $second->getParameterBag()->getProvidedTypes()['json']);
        self::assertSame(['array'], $second->getParameterBag()->getProvidedTypes()['custom']);
    }
}

class DeclaredProcessorTypes implements EnvVarProcessorInterface
{
    public static array $types = [];
    public static int $calls = 0;

    public static function getProvidedTypes(): array
    {
        ++self::$calls;

        return self::$types;
    }

    public function getEnv(string $prefix, string $name, Closure $getEnv): mixed
    {
        throw new LogicException('Registration must only inspect type declarations.');
    }
}

final class OverridingProcessorTypes extends DeclaredProcessorTypes
{
    public static function getProvidedTypes(): array
    {
        return ['new' => 'BackedEnum', 'json' => 'int|bool|int'];
    }
}
