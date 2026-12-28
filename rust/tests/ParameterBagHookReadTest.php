<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\ParameterBag;

final class ParameterBagHookReadTest extends TestCase
{
    public function testEachReadCallsTheHookOnce()
    {
        $bag = new HookedParameterBag(['a' => ['b' => 1], 'n' => null]);
        self::assertSame(['b' => 1], $bag->all('a'));
        self::assertSame([], $bag->all('missing'));
        self::assertSame([], $bag->all('n'));
        self::assertSame(['a' => ['b' => 1], 'n' => null], $bag->all());
        self::assertTrue($bag->has('n'));
        self::assertFalse($bag->has('missing'));
        self::assertSame(6, $bag->reads);
        self::assertSame('default', $bag->get('missing', 'default'));
        self::assertSame(7, $bag->reads);
        self::assertSame(['b' => 1], $bag->get('a', 'default'));
        self::assertSame(9, $bag->reads);
    }

    #[DataProvider('provideInvalidValues')]
    public function testInvalidValues(mixed $value, string $type)
    {
        foreach ([new ParameterBag(['a"%s' => $value]), new HookedParameterBag(['a"%s' => $value])] as $bag) {
            try {
                $bag->all('a"%s');
                self::fail('The value must be refused.');
            } catch (BadRequestException $e) {
                self::assertSame('Unexpected value for parameter "a"%s": expecting "array", got "'.$type.'".', $e->getMessage());
                self::assertSame(0, $e->getCode());
                self::assertNull($e->getPrevious());
                self::assertStringContainsString('throw new BadRequestException(', file($e->getFile())[$e->getLine() - 1]);
            }
        }
    }

    public static function provideInvalidValues(): iterable
    {
        yield [false, 'bool'];
        yield [1, 'int'];
        yield [1.5, 'float'];
        yield ['x', 'string'];
        yield [new stdClass(), 'stdClass'];
        yield [new class {}, 'class@anonymous'];
    }

    public function testAnExceptionOfTheHookIsKept()
    {
        $bag = new HookedParameterBag();
        $bag->error = new LogicException('hook');
        foreach (['all', 'has', 'get'] as $method) {
            try {
                $bag->$method('a');
                self::fail('The hook must fail.');
            } catch (LogicException $e) {
                self::assertSame($bag->error, $e);
            }
        }
    }
}

final class HookedParameterBag extends ParameterBag
{
    public int $reads = 0;
    public ?LogicException $error = null;

    protected array $parameters {
        get {
            ++$this->reads;
            if ($this->error) {
                throw $this->error;
            }

            return $this->parameters;
        }
    }
}
