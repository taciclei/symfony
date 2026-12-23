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
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\ParameterBag;

final class ParameterBagLifetimeTest extends TestCase
{
    public function testArrayErrorReleasesTheTemporaryValueWhileTheExceptionIsAlive(): void
    {
        $bag = new class extends ParameterBag {
            public int $reads = 0;
            public WeakReference $temporary;

            protected array $parameters {
                get {
                    ++$this->reads;
                    $value = new stdClass();
                    $this->temporary = WeakReference::create($value);

                    return ['row' => $value];
                }
            }
        };

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $bag->all('row');
            self::fail('Expected an invalid array value.');
        } catch (BadRequestException $error) {
            self::assertSame('Unexpected value for parameter "row": expecting "array", got "stdClass".', $error->getMessage());
            self::assertSame(1, $bag->reads);
            self::assertNull($bag->temporary->get());
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }
}
