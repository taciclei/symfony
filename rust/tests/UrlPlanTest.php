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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;

final class UrlPlanTest extends TestCase
{
    public function testRelativeAndAbsoluteCallsKeepSeparateRules()
    {
        $request = new class extends Request {
            public array $paths = [];

            public function getRelativeUriForPath(string $path): string
            {
                $this->paths[] = $path;

                return 'relative:'.$path;
            }
        };
        $helper = new UrlHelper(new RequestStack([$request]));
        $relative = [];
        foreach (['tel:1', 'A+1:two', 'mailto:local', 'x:y', 'tel:1'] as $path) {
            self::assertSame($path, $helper->getAbsoluteUrl($path));
            self::assertSame('relative:'.$path, $helper->getRelativePath($path));
            $relative[] = $path;
        }
        foreach (['//example.test', 'x://y', "a\0b://c", str_repeat('a', 4093).'://', str_repeat('a', 4094).'://'] as $path) {
            self::assertSame($path, $helper->getRelativePath($path));
            self::assertSame($path, $helper->getAbsoluteUrl($path));
        }
        self::assertSame($relative, $request->paths);
    }

    public function testEverySeparatorPositionAndPartialSuffixAfterWarmup()
    {
        $request = new class extends Request {
            public function getRelativeUriForPath(string $path): string
            {
                return 'local:'.$path;
            }
        };
        $helper = new UrlHelper(new RequestStack([$request]));
        self::assertSame('local:/warm', $helper->getRelativePath('/warm'));
        for ($offset = 1; $offset <= 64; ++$offset) {
            $prefix = str_repeat('a', $offset);
            foreach (['://', ':://', '/://x', ":/\0://", '/:/', ':', ':/', '//'] as $suffix) {
                $path = $prefix.$suffix;
                self::assertSame(str_contains($path, '://') ? $path : 'local:'.$path, $helper->getRelativePath($path));
            }
        }
    }
}
