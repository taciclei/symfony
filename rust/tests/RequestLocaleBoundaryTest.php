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

final class RequestLocaleBoundaryTest extends TestCase
{
    public function testDefaultLocaleWritesBeforeReadingCurrentLocale()
    {
        $request = new class extends Request {
            public array $calls = [];
            public array $frames = [];
            protected string $defaultLocale = 'en' {
                set {
                    $this->calls[] = ['write', $value];
                    $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
                    $this->defaultLocale = strtoupper($value);
                    $this->locale = 'kept';
                }
            }
            protected ?string $locale = null {
                get {
                    $this->calls[] = 'read';

                    return $this->locale;
                }
            }
        };
        $request->setDefaultLocale('fr');
        self::assertSame([['write', 'fr'], 'read'], $request->calls);
        self::assertSame('FR', $request->getDefaultLocale());
        self::assertSame('kept', $request->getLocale());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_default_locale', $request->frames, true));
    }

    public function testDefaultLocaleStopsAfterFailedPropertyWrite()
    {
        $request = new class extends Request {
            protected string $defaultLocale = 'en' {
                set => throw new RuntimeException('Locale write failed.');
            }
            protected ?string $locale = null {
                get => throw new LogicException('Unexpected locale read.');
            }
        };
        try {
            $request->setDefaultLocale('fr');
            self::fail('The default locale write must fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Locale write failed.', $error->getMessage());
        }
        self::assertSame('en', $request->getDefaultLocale());
    }
}
