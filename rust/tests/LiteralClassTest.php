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
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

final class LiteralClassTest extends TestCase
{
    public function testRootNamespaceIsAddedExactlyOnce()
    {
        $literal = $this->literal();
        foreach (['Item', '_', '_Shop2', 'App\\Controller\\Item42', 'app\\_2\\Data'] as $name) {
            self::assertSame('\\'.$name, $literal(var_export($name, true)));
            self::assertSame('\\'.$name, $literal(var_export('\\'.$name, true)));
        }
    }

    public function testNamesAreByteStrings()
    {
        $literal = $this->literal();
        foreach (["\x7f", "App\\\xff2", "A\x80\\_B", 'Café\\Écran'] as $name) {
            self::assertSame('\\'.$name, $literal(var_export($name, true)));
        }
    }

    public function testDollarInAnExpressionTakesPrecedence()
    {
        $literal = $this->literal();
        foreach (['$container->name', "'shop$'", 'bad-$name', '"$"', "\0\$"] as $expression) {
            self::assertSame('${($_ = '.$expression.') && false ?: "_"}', $literal($expression));
        }
    }

    public function testMalformedNamesKeepTheirOriginalDiagnostics()
    {
        $literal = $this->literal();
        foreach (['', '0', 'Shop', "''", "'2Cart'", "'bad-name'", "'App\\Cart'", "'App\\\\'", "'A\\\\\\\\B'", "'A\\\\2B'", "'A\0'", "'A\nB'", '"Quoted"'] as $source) {
            try {
                $literal($source);
                self::fail('Malformed class was accepted.');
            } catch (RuntimeException $e) {
                self::assertSame('Cannot dump definition because of invalid class name ('.($source ?: 'n/a').').', $e->getMessage());
            }
        }
    }

    public function testRepeatedCallsKeepTheFinalNewlineRule()
    {
        $literal = $this->literal();
        self::assertSame('\\Page', $literal("'Page'"));
        self::assertSame("\\Page'", $literal("'Page'\n"));
        self::assertSame('\\Page', $literal("'Page'"));
    }

    public function testRegularExpressionStateFollowsTheBranchTaken()
    {
        $literal = $this->literal();
        self::assertSame('\\Item', $literal("'Item'"));
        preg_match('//u', "\xff");
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        $literal('$name');
        self::assertSame(\PREG_BAD_UTF8_ERROR, preg_last_error());
        $literal("'Other'");
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }

    public function testLongNamesAndRepeatedSegments()
    {
        $literal = $this->literal();
        foreach ([str_repeat('A', 4097), str_repeat('App\\', 128).'Page'] as $name) {
            self::assertSame('\\'.$name, $literal(var_export($name, true)));
        }
    }

    private function literal(): Closure
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);

        return (new ReflectionMethod($dumper, 'dumpLiteralClass'))->getClosure($dumper);
    }
}
