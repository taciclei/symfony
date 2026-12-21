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
use Symfony\Component\DependencyInjection\Compiler\ResolveParameterPlaceHoldersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ParameterCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as ContainerRuntimeException;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class CompilerParametersTest extends TestCase
{
    public function testWholeParameterKeepsItsTypeAndTrailingBytesForceInterpolation()
    {
        $bag = new ParameterBag(['port' => 3306, 'empty' => null, 'flag' => false, 'values' => ['%port%']]);

        self::assertSame(3306, $bag->resolveString(value: '%port%'));
        self::assertNull($bag->resolveString('%empty%'));
        self::assertFalse($bag->resolveValue('%flag%'));
        self::assertSame([3306], $bag->resolveValue('%values%'));
        self::assertSame("3306\n", $bag->resolveString("%port%\n"));
        self::assertSame('33063306', $bag->resolveString('%port%%port%'));
    }

    public function testWhitespaceAndBinaryNames()
    {
        $bag = new ParameterBag(["a\0\xff" => 'binary', 'x' => 'end']);
        self::assertSame('binary', $bag->resolveString("%a\0\xff%"));
        self::assertSame("\xffbinary\0", $bag->resolveString("\xff%a\0\xff%\0"));
        foreach (["\t", "\n", "\v", "\f", "\r", ' '] as $space) {
            self::assertSame('%invalid'.$space.'end', $bag->resolveString('%invalid'.$space.'%x%'));
        }
        self::assertSame('{% block body %}', $bag->resolveString('{% block body %}'));
    }

    public function testEscapingIsDeferredAndFrozenValuesAreEscapedAgain()
    {
        $bag = new ParameterBag(['x' => 'app', 'text' => '%%%x%%% %%x%%']);
        self::assertSame('%%app%% %%x%%', $bag->resolveString('%text%'));
        $bag->resolve();
        self::assertSame('%app% %x%', $bag->get('text'));
        $frozen = new FrozenParameterBag($bag->all());
        self::assertSame('>%%app%% %%x%%<', $frozen->resolveString('>%text%<'));
    }

    public function testEachOccurrenceSeesTheCurrentBagAndPath()
    {
        $bag = new class(['a' => 'first', 'b' => 'second']) extends ParameterBag {
            public array $calls = [];

            public function get(string $name): string
            {
                $this->calls[] = $name;
                $value = parent::get($name);
                $this->set('a', 'again');

                return $value;
            }
        };

        self::assertSame('first-second-again', $bag->resolveString('%a%-%b%-%a%', ['root' => true]));
        self::assertSame(['a', 'b', 'a'], $bag->calls);
    }

    public function testSuspendedGetterReadsSubsequentChanges()
    {
        $bag = new class(['after' => 'before']) extends ParameterBag {
            public function get(string $name): string
            {
                return 'pause' === $name ? Fiber::suspend($name) : parent::get($name);
            }
        };
        $fiber = new Fiber(static fn () => $bag->resolveString('a%pause%:%after%'));
        self::assertSame('pause', $fiber->start());
        $bag->set('after', 'new');
        $fiber->resume('b');
        self::assertSame('ab:new', $fiber->getReturn());
    }

    public function testCallbackFailureAndTheNextMatchKeepThePcreErrorState()
    {
        $bag = new ParameterBag(['x' => 'ok', 'wrong' => []]);
        $bag->resolveString('hello %x%');
        for ($i = 0; $i < 2; ++$i) {
            try {
                $bag->resolveString('/%wrong%');
                self::fail('An embedded array must fail.');
            } catch (ContainerRuntimeException $e) {
                self::assertSame(\PREG_INTERNAL_ERROR, preg_last_error());
                self::assertStringContainsString('parameter "wrong" of type "array"', $e->getMessage());
            }
            self::assertSame('ok', $bag->resolveString('%x%'));
            self::assertSame(\PREG_NO_ERROR, preg_last_error());
        }
    }

    public function testAWholeMissingParameterDoesNotFailInsideAReplacement()
    {
        $bag = new ParameterBag(['known' => 'ok']);
        $bag->resolveString('hello %known%');
        try {
            $bag->resolveString('%unknown%');
            self::fail('Expected a missing parameter.');
        } catch (ParameterNotFoundException $e) {
            self::assertSame(\PREG_NO_ERROR, preg_last_error());
            self::assertSame('unknown', $e->getKey());
        }
    }

    public function testCircularPathAndRetryAfterFailure()
    {
        $bag = new ParameterBag(['url' => 'tcp://%host%', 'host' => '%url%']);
        try {
            $bag->resolveString('%url%');
            self::fail('Expected a circular reference.');
        } catch (ParameterCircularReferenceException $e) {
            self::assertSame(['url', 'host'], $e->getParameters());
        }

        $bag->set('host', 'db');
        self::assertSame('tcp://db', $bag->resolveString('%url%'));
    }

    public function testLongLiteralsAndManyReplacementsKeepEveryByte()
    {
        $bag = new ParameterBag(['x' => 'raw']);
        foreach ([4096, 65536] as $length) {
            $start = str_repeat("\xff", $length);
            self::assertSame($start.'raw', $bag->resolveString($start.'%x%'));
        }
        foreach ([128, 129, 512] as $count) {
            self::assertSame(str_repeat('raw-', $count), $bag->resolveString(str_repeat('%x%-', $count)));
        }
    }

    public function testTheCompilerResolvesArgumentKeysAndEnvironmentPlaceholders()
    {
        $bag = new EnvPlaceholderParameterBag(['key' => 'version', 'port' => 3306, 'service' => stdClass::class]);
        $container = new ContainerBuilder($bag);
        $definition = $container->register('app', '%service%')->setArguments([
            ['%key%' => 'v%env(APP_VERSION)%', 'port' => '%port%'],
        ]);
        (new ResolveParameterPlaceHoldersPass())->process($container);

        self::assertSame(stdClass::class, $definition->getClass());
        self::assertSame([['version' => 'v'.$bag->get('env(APP_VERSION)'), 'port' => 3306]], $definition->getArguments());
        self::assertCount(1, $bag->getEnvPlaceholders()['APP_VERSION']);
    }
}
