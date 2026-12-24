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
use Symfony\Component\HttpFoundation\Response;

final class StatusHookRecoveryTest extends TestCase
{
    public function testStatusReadersKeepTheirOwnerAcrossSuspensionAndThrow()
    {
        $response = new class extends Response {
            public int $calls = 0;
            public Throwable $error;
            protected int $statusCode {
                get {
                    return match (++$this->calls) {
                        1 => 201,
                        2 => Fiber::suspend('second') ?? throw $this->error,
                        3 => 199,
                        default => 202,
                    };
                }
            }

            public function __construct()
            {
                $this->error = new LogicException('Status unavailable.');
            }
        };
        $fiber = new Fiber($response->isSuccessful(...));
        self::assertSame('second', $fiber->start());
        self::assertFalse($response->isSuccessful());
        try {
            $fiber->resume();
            self::fail('The suspended reader must throw.');
        } catch (LogicException $e) {
            self::assertSame($response->error, $e);
        }
        self::assertSame(3, $response->calls);
        self::assertTrue($response->isSuccessful());
        self::assertSame(5, $response->calls);
    }
}
