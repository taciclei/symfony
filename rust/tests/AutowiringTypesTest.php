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
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\TypedReference;

final class AutowiringTypesTest extends TestCase
{
    public function testTargetWordsUseByteBoundaries()
    {
        $target = new Target('  URL.client_ID--2.test');
        self::assertSame('uRLClientID2Test', $target->getParsedName());
        $target->name = "\xff_key.\x7f\0check";
        self::assertSame("\xffKey\x7fCheck", $target->getParsedName());
        $target->name = '---';
        self::assertSame('', $target->getParsedName());
        $target->name = null;
        $this->expectException(LogicException::class);
        $target->getParsedName();
    }

    public function testTargetReflectionKeepsRawAndParsedNames()
    {
        $f = static function (#[Target('custom_HTTP')] $client, #[Target('custom.http')] $other, #[Target('8-name')] $invalid): void {};
        [$client, $other, $invalid] = (new ReflectionFunction($f))->getParameters();
        self::assertSame('custom_HTTP', Target::parseName($client, $attribute, $parsed));
        self::assertSame('customHTTP', $parsed);
        self::assertSame('customHttp', Target::parseName($other, $attribute, $parsed));
        self::assertSame('custom.http', $attribute->name);
        self::assertSame('customHttp', $parsed);
        $this->expectException(InvalidArgumentException::class);
        Target::parseName($invalid);
    }

    public function testNamedAliasForAnIntersectionInTheCompiler()
    {
        $container = new ContainerBuilder();
        $container->register('client', AutowiringTestClient::class);
        foreach ([AutowiringTestReader::class, AutowiringTestWriter::class] as $type) {
            $container->setAlias('.'.$type.' $custom.client', 'client');
        }
        $definition = $container->register('consumer', AutowiringTestConsumer::class)->setAutowired(true);
        (new AutowirePass())->process($container);
        self::assertSame('client', (string) $definition->getArgument(0));
    }

    public function testScalarRemovalPreservesGroupsDuplicatesAndFalse()
    {
        $container = new ContainerBuilder();
        $pass = $this->newPass($container);
        $method = new ReflectionMethod($pass, 'getAutowiredReference');
        foreach ([
            'Z|int|string|A|Z|null|object|iterable|array|callable|bool|float' => 'A|Z|Z',
            'Z|(Y&X)|null' => '(Y&X)|Z',
            'false|string|A' => 'A|false',
            'B&A' => 'A&B',
            '10|2' => '2|10',
            "Z|\xff|\x7fA" => "Z|\x7fA|\xff",
        ] as $raw => $filtered) {
            $container->register($filtered, stdClass::class);
            $input = new TypedReference($raw, $raw, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
            $output = $method->invoke($pass, $input, true);
            self::assertSame($filtered, (string) $output);
            self::assertSame($filtered, $output->getType());
            self::assertSame(ContainerInterface::IGNORE_ON_INVALID_REFERENCE, $output->getInvalidBehavior());
        }
    }

    public function testExplicitNameWinsBeforeParsedName()
    {
        $container = new ContainerBuilder();
        $pass = $this->newPass($container);
        $method = new ReflectionMethod($pass, 'getAutowiredReference');
        $container->register('A $fooBar', stdClass::class);
        $input = new TypedReference('A', 'A', name: 'foo-bar');
        self::assertSame('A $fooBar', (string) $method->invoke($pass, $input, true));
        $container->register('A $foo-bar', stdClass::class);
        self::assertSame('A $foo-bar', (string) $method->invoke($pass, $input, true));
        $container->register('.A $foo-bar', stdClass::class);
        $input = new TypedReference('A', 'A', attributes: [new Target('foo-bar')]);
        self::assertSame('.A $foo-bar', (string) $method->invoke($pass, $input, true));
    }

    public function testAliasIndexAndTargetOverride()
    {
        $pass = $this->newPass(new ContainerBuilder());
        $property = new ReflectionProperty($pass, 'autowiringAliases');
        $property->setValue($pass, []);
        $populate = new ReflectionMethod($pass, 'populateAutowiringAlias');
        $type = AutowirePass::class;
        foreach ([$type.' $foo-bar', $type.' $1test', '\\'.$type, $type.' $x.y', $type."\0"] as $id) {
            $populate->invoke($pass, $id);
        }
        self::assertSame([], $property->getValue($pass));
        $populate->invoke($pass, $type.' $arg', '.'.$type.' $client.name');
        $populate->invoke($pass, $type.' $arg2'."\n");
        $populate->invoke($pass, $type.' $'."\xff");
        $populate->invoke($pass, $type);
        self::assertSame([$type => ['client.name' => 'client.name', 'arg2' => 'arg2', "\xff" => "\xff", '' => '']], $property->getValue($pass));
    }

    public function testChangedChainsAndCycles()
    {
        $container = new ContainerBuilder();
        $pass = $this->newPass($container);
        $method = new ReflectionMethod($pass, 'resolveAlias');
        $container->setAlias('a', 'b');
        $container->setAlias('b', 'c');
        self::assertSame('c', $method->invoke($pass, 'a'));
        $container->setAlias('c', 'b');
        self::assertSame('b', $method->invoke($pass, 'a'));
        self::assertSame('c', $method->invoke($pass, 'c'));
        $container->setAlias('b', 'd');
        self::assertSame('d', $method->invoke($pass, 'a'));
    }

    public function testCustomBuilderSeesEveryAliasLookup()
    {
        $container = new class extends ContainerBuilder {
            public array $seen = [];

            public function hasAlias(string $id): bool
            {
                $this->seen[] = $id;

                return parent::hasAlias($id);
            }
        };
        $container->setAlias('a', 'b');
        $container->setAlias('b', 'c');
        $container->seen = [];
        $pass = $this->newPass($container);
        self::assertSame('c', (new ReflectionMethod($pass, 'resolveAlias'))->invoke($pass, 'a'));
        self::assertSame(['a', 'b', 'c'], $container->seen);
    }

    private function newPass(ContainerBuilder $container): AutowirePass
    {
        $pass = new AutowirePass();
        (new ReflectionProperty($pass, 'container'))->setValue($pass, $container);

        return $pass;
    }
}

interface AutowiringTestReader
{
}

interface AutowiringTestWriter
{
}

final class AutowiringTestClient implements AutowiringTestReader, AutowiringTestWriter
{
}

final class AutowiringTestConsumer
{
    public function __construct(#[Target('custom.client')] public AutowiringTestReader&AutowiringTestWriter $client)
    {
    }
}
