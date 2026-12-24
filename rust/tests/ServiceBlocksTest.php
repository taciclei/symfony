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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;

final class ServiceBlocksTest extends TestCase
{
    public function testEmptyLinesAndTerminalNewlines()
    {
        $wrap = $this->wrapper();
        self::assertSame($this->block(''), $wrap(''));
        self::assertSame($this->block("\n\n"), $wrap("\n\n"));
        self::assertSame($this->block("\n    alpha\n\n    beta\n"), $wrap("\nalpha\n\nbeta\n"));
    }

    public function testOnlySingleZeroIsFalse()
    {
        $wrap = $this->wrapper();
        self::assertSame($this->block("0\n    00\n    0 \n    -0\n0"), $wrap("0\n00\n0 \n-0\n0"));
    }

    public function testBinaryDataAndCarriageReturns()
    {
        $wrap = $this->wrapper();
        self::assertSame($this->block("    \r\n    \xFF\0\n    0\r\n"), $wrap("\r\n\xFF\0\n0\r\n"));
    }

    public function testNoExtraNewlineBeforeClosingBrace()
    {
        $wrap = $this->wrapper();
        self::assertSame($this->block('    code'), $wrap('code'));
    }

    public function testConsecutiveBlocksDoNotShareOutput()
    {
        $wrap = $this->wrapper();
        for ($i = 1; $i <= 5; ++$i) {
            self::assertSame($this->block("    line$i\n0\n"), $wrap("line$i\n0\n"));
        }
    }

    public function testIndentedLimitIncludesThePrefix()
    {
        $wrap = $this->wrapper();
        foreach ([1048572, 1048573] as $size) {
            $line = str_repeat('x', $size);
            self::assertSame($this->block('    '.$line), $wrap($line));
        }
    }

    public function testUnconditionalCodeIsUnchanged()
    {
        $wrap = $this->wrapper();
        self::assertSame("a\n0\n\nb", $wrap("a\n0\n\nb", []));
    }

    public function testReflectedAndOrdinaryCallsAgree()
    {
        $wrap = $this->wrapper();
        $closure = $this->wrapper(true);
        foreach (["abc\n", "\n0\n", "a\r\nb\n\n", "\x00"] as $value) {
            self::assertSame($wrap($value), $closure($value));
        }
    }

    private function block(string $body): string
    {
        return "        if (isset(\$container->services['page'])) {\n".$body."        }\n";
    }

    private function wrapper(bool $reflected = false): Closure
    {
        $builder = new ContainerBuilder();
        $builder->register('page', stdClass::class)->setSynthetic(true)->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['build_time' => 1234567890]);
        $ref = new Reference('page', ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $method = new ReflectionMethod($dumper, 'wrapServiceConditionals');
        $call = $reflected ? $method->getClosure($dumper) : static fn ($args, $body) => $method->invoke($dumper, $args, $body);

        return static fn ($body, $args = null) => $call($args ?? [$ref], $body);
    }
}
