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
use Symfony\Component\Filesystem\Filesystem;
use SymfonyRustIntegration\Scenario;

final class LifecycleTest extends TestCase
{
    #[DataProvider('modes')]
    public function testKernelReusesAndResetsServicesAcrossNestedAndExceptionalRequests(bool $debug)
    {
        $directory = sys_get_temp_dir().'/symfony-rust-lifecycle-'.bin2hex(random_bytes(8));
        try {
            $result = Scenario::run($directory, $debug, 50);
            self::assertSame(['iterations' => 50, 'nested' => true, 'exception' => true, 'early_response' => true, 'shutdown' => true, 'collected' => true, 'native' => extension_loaded('symfony_rust')], $result);
        } finally {
            (new Filesystem())->remove($directory);
        }
    }

    public static function modes(): iterable
    {
        yield 'compiled' => [false];
        yield 'debug' => [true];
    }
}
