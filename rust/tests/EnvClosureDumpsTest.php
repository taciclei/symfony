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
use Symfony\Component\DependencyInjection\Argument\EnvClosure;
use Symfony\Component\DependencyInjection\Argument\EnvClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\EnvNotFoundException;

final class EnvClosureDumpsTest extends TestCase
{
    public function testCompiledArgumentReadsTheEnvironmentOnlyWhenInvoked()
    {
        $name = 'SYMFONY_RUST_TEST_'.bin2hex(random_bytes(8));
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.environment', 'test');
        $value = $builder->getParameterBag()->resolveValue('%env('.$name.')%');
        $builder->register('controller', stdClass::class)->setPublic(true)
            ->setProperty('required', new EnvClosureArgument($value))
            ->setProperty('optional', new EnvClosureArgument($value, false))
            ->setProperty('label', new EnvClosureArgument('store:'.$value, 'offline', true));
        $builder->compile();
        $class = 'EnvClosureContainer'.bin2hex(random_bytes(8));
        $file = tempnam(sys_get_temp_dir(), 'env-closure');
        try {
            file_put_contents($file, (new PhpDumper($builder))->dump(['class' => $class, 'debug' => false]));
            require $file;
            $controller = (new $class())->get('controller');
            self::assertInstanceOf(Closure::class, $controller->required);
            self::assertInstanceOf(Closure::class, $controller->optional);
            self::assertInstanceOf(EnvClosure::class, $controller->label);
            self::assertFalse(($controller->optional)());
            self::assertSame('offline', (string) $controller->label);

            $ready = (new $class())->get('controller');
            $_ENV[$name] = 'open';
            self::assertSame('open', ($ready->required)());
            self::assertSame('open', ($ready->optional)());
            self::assertSame('store:open', (string) $ready->label);
            unset($_ENV[$name]);
            $this->expectException(EnvNotFoundException::class);
            ((new $class())->get('controller')->required)();
        } finally {
            unset($_ENV[$name]);
            unlink($file);
        }
    }

    public function testEachDistinctPlaceholderIsCountedOncePerExport()
    {
        [$builder, $dumper, $a, $b] = self::fixture();
        $counts = $builder->getEnvCounters();
        $render = self::renderer();
        $arg = new EnvClosureArgument($a.'-'.$b.$a, $b);
        $expected = <<<'PHP'
            new \Symfony\Component\DependencyInjection\Argument\EnvClosure(fn () => $container->getEnv('SYMFONY_RUST_TEST_A').'-'.$container->getEnv('string:SYMFONY_RUST_TEST_B').''.$container->getEnv('string:SYMFONY_RUST_TEST_A'), $container->getEnv('SYMFONY_RUST_TEST_B'))->__invoke(...)
            PHP;
        ++$counts['SYMFONY_RUST_TEST_A'];
        $counts['SYMFONY_RUST_TEST_B'] += 2;
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame($expected, $render($dumper, $arg));
            self::assertSame($counts, $builder->getEnvCounters());
        }
        self::assertSame('fn () => $container->getEnv(\'SYMFONY_RUST_TEST_A\')', $render($dumper, new EnvClosureArgument($a)));
        ++$counts['SYMFONY_RUST_TEST_A'];
        self::assertSame($counts, $builder->getEnvCounters());
    }

    public function testDefaultReusesThePendingExport()
    {
        [$builder, $dumper, $a] = self::fixture();
        $counts = $builder->getEnvCounters();
        $call = '$container->getEnv(\'SYMFONY_RUST_TEST_A\')';
        $arg = new EnvClosureArgument($a, $a, true);
        self::assertSame('new \\'.EnvClosure::class.'(fn () => '.$call.', '.$call.')', self::renderer()($dumper, $arg));
        ++$counts['SYMFONY_RUST_TEST_A'];
        self::assertSame($counts, $builder->getEnvCounters());
    }

    public function testEscapingAndFalseyDefaults()
    {
        [, $dumper, $a] = self::fixture();
        $render = self::renderer();
        foreach ([0, false, '', '0', -0.25, \PHP_INT_MIN, "a\\b'c", ['a', 0]] as $default) {
            $arg = new EnvClosureArgument("a\\b'".$a.'end', $default);
            $expected = 'new \\'.EnvClosure::class.'(fn () => '.var_export("a\\b'", true).'.$container->getEnv(\'string:SYMFONY_RUST_TEST_A\').\'end\', '.var_export($default, true).')->__invoke(...)';
            self::assertSame($expected, $render($dumper, $arg));
        }
        self::assertSame('new \\'.EnvClosure::class.'(fn () => \'plain\', NULL)', $render($dumper, new EnvClosureArgument('plain', null, true)));
    }

    public function testCustomGettersCanChangeTheResultAndThrow()
    {
        [, $dumper, $a] = self::fixture();
        $arg = new class($a) extends EnvClosureArgument {
            public array $calls = [];

            public function getValue(): string
            {
                $this->calls[] = __FUNCTION__;

                return 'override';
            }

            public function getDefault(): mixed
            {
                $this->calls[] = __FUNCTION__;
                if (4 === count($this->calls)) {
                    throw new LogicException('second read');
                }

                return 0;
            }

            public function isStringable(): bool
            {
                $this->calls[] = __FUNCTION__;

                return false;
            }
        };
        try {
            self::renderer()($dumper, $arg);
            self::fail('Expected the second default getter to throw.');
        } catch (LogicException $e) {
            self::assertSame('second read', $e->getMessage());
        }
        self::assertSame(['getValue', 'getDefault', 'isStringable', 'getDefault'], $arg->calls);
    }

    private static function renderer(): Closure
    {
        return Closure::bind(static fn ($dumper, $arg) => $dumper->dumpValue($arg), null, PhpDumper::class);
    }

    private static function fixture(): array
    {
        $builder = new ContainerBuilder();
        $a = $builder->getParameterBag()->resolveValue('%env(SYMFONY_RUST_TEST_A)%');
        $b = $builder->getParameterBag()->resolveValue('%env(SYMFONY_RUST_TEST_B)%');
        $builder->register('controller', stdClass::class)->setPublic(true)
            ->setProperty('first', new EnvClosureArgument($a))
            ->setProperty('second', new EnvClosureArgument($b));
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);

        return [$builder, $dumper, $a, $b];
    }
}
