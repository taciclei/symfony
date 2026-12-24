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
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class UploadedSizeBoundaryTest extends TestCase
{
    #[DataProvider('provideSizes')]
    public function testSizeParsingKeepsPhpPrefixSuffixAndOverflowRules(string $value, int|float $expected)
    {
        self::assertSame($expected, (new ReflectionMethod(UploadedFile::class, 'parseFilesize'))->invoke(null, $value));
    }

    public static function provideSizes(): array
    {
        return [[(string) \PHP_INT_MAX.'t', \PHP_INT_MAX * 1024 * 1024 * 1024 * 1024], ['9007199254740991k', 9007199254740991 * 1024], ['9007199254740992k', 9007199254740992 * 1024], ['-9007199254740992k', -9007199254740992 * 1024], ['8796093022207m', 8796093022207 * 1024 * 1024], ['8796093022208m', 8796093022208 * 1024 * 1024], ['8589934592g', 8589934592 * 1024 * 1024 * 1024], ['', 0], ['0', 0], ['-1', -1], ['00k', 0], ['010k', 8192], ['08k', 0], ['0x10k', 16384], ['+0x10M', 16777216], ['++10k', 10240], ['+-2k', -2048], [' 010k', 10240], ['1.5k', 1024], ['1e2k', 102400], ['1e309k', 0], ['0x10B', 267], ['1KB', 1], ['10 k', 10240], ['10k ', 10], ['-0x10k', 0], ['0b1k', 0], ['1T', 1099511627776], ['1G', 1073741824], ['+++', 0], ["12\0k", 12288], ["12\xff", 12], [(string) \PHP_INT_MAX.'k', \PHP_INT_MAX * 1024], ['9007199254740993k', 9007199254740993 * 1024], ['-9007199254740993k', -9007199254740993 * 1024], ['8388608t', 8388608 * 1024 * 1024 * 1024 * 1024], ['-8388609t', -8388609 * 1024 * 1024 * 1024 * 1024]];
    }
}
