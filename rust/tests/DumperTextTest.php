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

final class DumperTextTest extends TestCase
{
    public function testWholeParametersRetainTypes()
    {
        $dump = $this->fixture();
        self::assertSame('true', $dump('%a%'));
        self::assertSame('17', $dump('%b%'));
        self::assertSame('NULL', $dump('%none%'));
        self::assertSame("'shop'", $dump('%key%'));
        self::assertSame("\$container->parameters['list']", $dump('%list%'));
        self::assertSame("\$container->getParameter('missing')", $dump('%missing%'));
    }

    public function testExportedTextUsesThePreviousByteAcrossMatches()
    {
        $dump = $this->fixture();
        self::assertSame("''.true.'%b%'", $dump('%a%%b%'));
        self::assertSame("'%%a%'", $dump('%%%a%%'));
        self::assertSame("'pay % '.'shop'.' '.17.''", $dump('pay %% %key% %b%'));
        self::assertSame("'x%a\\'b% '.'shop'.''", $dump("x%a'b% %key%"));
        self::assertSame("'x%a b% y'.true.''", $dump('x%a b% y%a%'));
    }

    public function testPercentPairsAreReducedAfterInterpolation()
    {
        $dump = $this->fixture();
        self::assertSame("'x%%y'", $dump('%content%'));
        self::assertSame("'x'.'x%y'.''", $dump('x%content%'));
        self::assertSame("'a\xff%b'", $dump("a\xff%%b"));
        self::assertSame("'%.%'", $dump('%%.%%'));
        self::assertSame("'plain %a%'", $dump('plain %a%', false));
    }

    public function testLongExportsAndManyParameters()
    {
        $dump = $this->fixture();
        foreach ([128, 129] as $count) {
            self::assertSame("'".str_repeat("x'.17.'", $count)."'", $dump(str_repeat('x%b%', $count)));
        }
        $prefix = str_repeat('a', 65536);
        self::assertSame("'".$prefix."'.true.''", $dump($prefix.'%a%'));
    }

    public function testExportAndLookupOrder()
    {
        $builder = new class extends ContainerBuilder {
            public array $seen = [];

            public function resolveEnvPlaceholders(mixed $value, string|bool|null $format = null, ?array &$usedEnvs = null): mixed
            {
                if ("'example'" === $value) {
                    $this->seen[] = 'export';

                    return "'%b% then %a%'";
                }

                return parent::resolveEnvPlaceholders($value, $format, $usedEnvs);
            }

            public function hasParameter(string $name): bool
            {
                $this->seen[] = $name;

                return parent::hasParameter($name);
            }
        };
        $dump = $this->fixture($builder);
        $builder->seen = [];
        self::assertSame("''.17.' then '.true.''", $dump('example'));
        self::assertSame(['export', 'b', 'a'], $builder->seen);
        $builder->seen = [];
        self::assertSame("''.17.' then '.true.''", $dump('example'));
        self::assertSame(['b', 'a'], $builder->seen);
    }

    public function testThrowingLookupKeepsExceptionAndPatternError()
    {
        $builder = new class extends ContainerBuilder {
            public ?Throwable $failure = null;

            public function hasParameter(string $name): bool
            {
                if ('fault' === $name) {
                    throw $this->failure;
                }

                return parent::hasParameter($name);
            }
        };
        $dump = $this->fixture($builder);
        $builder->failure = new LogicException('No value.');
        foreach (['item %fault%' => \PREG_INTERNAL_ERROR, '%fault%' => \PREG_NO_ERROR] as $text => $error) {
            try {
                $dump($text);
                self::fail('The parameter lookup should have failed.');
            } catch (LogicException $e) {
                $actual = preg_last_error();
                self::assertSame($builder->failure, $e);
                self::assertSame($error, $actual);
            }
        }
        self::assertSame("'ok'", $dump('ok'));
    }

    private function fixture(?ContainerBuilder $builder = null): Closure
    {
        $builder ??= new ContainerBuilder();
        foreach (['a' => true, 'b' => 17, 'key' => 'shop', 'list' => ['ok'], 'none' => null, 'content' => 'x%%%%y'] as $name => $value) {
            $builder->setParameter($name, $value);
        }
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dump = (fn (string $value, bool $interpolate = true) => $this->dumpValue($value, $interpolate))->bindTo($dumper, $dumper);
        $dump('warmup');

        return $dump;
    }
}
