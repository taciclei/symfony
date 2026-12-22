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
use Symfony\Component\Config\Definition\BaseNode;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException as InvalidParameter;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;

final class PlaceholderValuesTest extends TestCase
{
    protected function tearDown(): void
    {
        BaseNode::resetPlaceholders();
    }

    private function runPass(ValidationPlaceholderBag $bag): array
    {
        $container = new class($bag) extends ContainerBuilder {
            public function getExtensions(): array
            {
                return ['plain' => new stdClass()];
            }
        };
        (new ValidateEnvPlaceholdersPass())->process($container);

        return (new ReflectionProperty(BaseNode::class, 'placeholders'))->getValue();
    }

    public function testRawDefaultsAndTypedValues()
    {
        $bag = new ValidationPlaceholderBag(['env(EMPTY)' => null, 'env(VALUE)' => 'text']);
        $bag->groups = ['MISSING' => ['a'], 'EMPTY' => ['b'], 'VALUE' => ['c', 'd'], 'unknown:X' => ['e'], 'custom:Y' => ['f']];
        $bag->setProvidedTypes(['custom' => ['bool', 'array', 'int', 'float', 'string', BackedEnum::class, 'bool']]);
        self::assertSame([
            'a' => ['string' => ''],
            'b' => ['string' => null],
            'c' => ['string' => 'text'],
            'd' => ['string' => 'text'],
            'e' => ['string' => ''],
            'f' => ['bool' => false, 'array' => [], 'int' => 0, 'float' => 0.0, 'string' => '', BackedEnum::class => null],
        ], $this->runPass($bag));
    }

    public function testNestedDefaultsKeepTheFirstPositionAndLastValue()
    {
        $bag = new ValidationPlaceholderBag(['one' => 1, 'two' => 2, 'flag' => true, '' => ['a'], 'env()' => 'tail']);
        $bag->groups = [
            'default:one:default:flag:default:two:custom:X' => ['a'],
            'default::X' => ['b'],
            'default:one' => ['c'],
            'custom:default:one:X' => ['d'],
        ];
        $bag->setProvidedTypes(['custom' => ['string', 'bool']]);
        self::assertSame([
            'a' => ['int' => 2, 'bool' => false, 'string' => ''],
            'b' => ['array' => ['a'], 'string' => ''],
            'c' => ['int' => 1, 'string' => 'tail'],
            'd' => ['string' => '', 'bool' => false],
        ], $this->runPass($bag));
    }

    public function testUnusedGroupsAndNumericKeys()
    {
        $bag = new ValidationPlaceholderBag(['env(12)' => 'twelve']);
        $bag->groups = [12 => ['number'], '1:NAME' => ['prefix']];
        $bag->unused = ['1:NAME' => ['ignored'], '01:NAME' => ['leading'], 'default:missing:custom:V' => ['unpacked']];
        $bag->setProvidedTypes([1 => ['int'], '01' => ['float'], 'custom' => ['7', '3']]);
        self::assertSame([
            'number' => ['string' => 'twelve'],
            'prefix' => ['int' => 0],
            'leading' => ['float' => 0.0],
            'unpacked' => ['string' => '', null, null],
        ], $this->runPass($bag));
        self::assertSame([], $bag->unused);
    }

    public function testEnumDefaultsAndSparseTypeLists()
    {
        $bag = new ValidationPlaceholderBag(['choice' => ValidationDefault::First]);
        $bag->groups = ['default:choice:odd:X' => ['a']];
        $bag->setProvidedTypes(['odd' => [5 => 'array', 8 => 'int']]);
        self::assertSame(['a' => [ValidationDefault::class => ValidationDefault::First, 'array' => [], 'int' => 0]], $this->runPass($bag));
    }

    public function testAnEarlierCallbackCanMutateReferencedTypes()
    {
        $types = ['bool'];
        $bag = new ValidationPlaceholderBag();
        $bag->groups = ['first:A' => ['a'], 'last:B' => ['b']];
        $callback = static function () use (&$types) {
            $types = ['int'];
            yield 'string';
        };
        $bag->setProvidedTypes(['first' => $callback(), 'last' => &$types]);
        self::assertSame(['a' => ['string' => ''], 'b' => ['int' => 0]], $this->runPass($bag));
    }

    public function testEmptyDeclarationStopsBeforeCleanup()
    {
        $bag = new ValidationPlaceholderBag();
        $bag->groups = ['first:A' => ['a'], 'empty:B' => ['b']];
        $bag->unused = ['last:C' => ['c']];
        $bag->setProvidedTypes(['empty' => []]);
        try {
            $this->runPass($bag);
            self::fail('An empty type list must be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('At least one value must be provided.', $e->getMessage());
        }
        self::assertSame(['a' => ['string' => '']], (new ReflectionProperty(BaseNode::class, 'placeholders'))->getValue());
        self::assertSame(['last:C' => ['c']], $bag->unused);
    }

    public function testInvalidParameterFailsBeforeReadingGroups()
    {
        $bag = new ValidationPlaceholderBag(['ordinary' => 1]);
        $this->runPass($bag);
        $bag->exposed = [' 1.5' => true];
        $this->expectException(InvalidParameter::class);
        $this->expectExceptionMessage('The parameter name " 1.5" cannot be numeric.');
        $this->runPass($bag);
    }

    public function testDefaultSnapshotPrecedesProcessorCallbacks()
    {
        $bag = new ValidationPlaceholderBag(['env(NAME)' => 'original']);
        $bag->groups = ['NAME' => ['value']];
        $bag->onTypes = static function () use ($bag) {
            $bag->set('env(NAME)', 'new');
        };
        self::assertSame(['value' => ['string' => 'original']], $this->runPass($bag));
        self::assertSame(['value' => ['string' => 'new']], $this->runPass($bag));
    }
}

enum ValidationDefault
{
    case First;
}

final class ValidationPlaceholderBag extends EnvPlaceholderParameterBag
{
    public array $groups = [];
    public array $unused = [];
    public ?array $exposed = null;
    public ?Closure $onTypes = null;

    public function all(): array
    {
        return $this->exposed ?? parent::all();
    }

    public function getProvidedTypes(): array
    {
        if ($this->onTypes) {
            ($this->onTypes)();
        }

        return parent::getProvidedTypes();
    }

    public function getEnvPlaceholders(): array
    {
        return $this->groups;
    }

    public function getUnusedEnvPlaceholders(): array
    {
        return $this->unused;
    }

    public function clearUnusedEnvPlaceholders(): void
    {
        $this->unused = [];
    }
}
