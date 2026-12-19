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
use Symfony\Component\HttpFoundation\Exception\UnexpectedValueException;
use Symfony\Component\HttpFoundation\ParameterBag;

final class ParameterBagReferenceReturnTest extends TestCase
{
    #[DataProvider('conversions')]
    public function testNullFilterReferenceKeepsTheConversionException(string $method, string $type)
    {
        $bag = new class extends ParameterBag {
            private mixed $result = null;

            public function &filter(string $key, mixed $default = null, int $filter = \FILTER_DEFAULT, mixed $options = []): mixed
            {
                return $this->result;
            }
        };
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage(sprintf('Parameter value "key" cannot be converted to "%s".', $type));
        $bag->$method('key');
    }

    public static function conversions(): iterable
    {
        yield ['getInt', 'int'];
        yield ['getBoolean', 'bool'];
    }
}
