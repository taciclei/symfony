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
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;

final class RequestPcreBoundaryTest extends TestCase
{
    public function testHostValidationPreservesConfiguredPcreFailures()
    {
        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            $request = new Request([], [], [], [], [], ['HTTP_HOST' => 'example.test']);
            try {
                $request->getHost();
                self::fail('The configured PCRE limit must be honored.');
            } catch (SuspiciousOperationException $error) {
                self::assertSame('Invalid Host "example.test".', $error->getMessage());
                self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
            }
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testPortRemovalRetainsPcreFailureAndScalarDiagnostic()
    {
        $request = new Request([], [], [], [], [], ['HTTP_HOST' => 'example.test:80']);
        $limit = ini_set('pcre.backtrack_limit', '0');
        $warnings = [];
        set_error_handler(static function (int $number, string $message) use (&$warnings) {
            $warnings[] = [$number, $message];

            return true;
        });
        try {
            self::assertSame('', $request->getHost());
            self::assertSame([[\E_DEPRECATED, 'strtolower(): Passing null to parameter #1 ($string) of type string is deprecated']], $warnings);
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        } finally {
            restore_error_handler();
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testHostValidationUpdatesPcreErrorState()
    {
        $limit = ini_set('pcre.backtrack_limit', '0');
        preg_match('/(a+)+$/', 'aaaab');
        ini_set('pcre.backtrack_limit', $limit);
        self::assertTrue((new ReflectionMethod(Request::class, 'isHostValid'))->invoke(null, 'example.test'));
        self::assertSame(\PREG_NO_ERROR, preg_last_error());
    }
}
