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
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;

final class RequestLanguageBoundaryTest extends TestCase
{
    #[DataProvider('provideLocaleComponents')]
    public function testLocaleNormalizationKeepsBytesAndCombinationKeys(string $locale, array $components, string $formatted, array $combinations)
    {
        self::assertSame($components, (new ReflectionMethod(Request::class, 'getLanguageComponents'))->invoke(null, $locale));
        self::assertSame($formatted, (new ReflectionMethod(Request::class, 'formatLocale'))->invoke(null, $locale));
        self::assertSame($combinations, (new ReflectionMethod(Request::class, 'getLanguageCombinations'))->invoke(null, $locale));
    }

    public static function provideLocaleComponents(): array
    {
        return [
            ['FR_latn_fr-variant', ['fr', 'Latn', 'FR'], 'fr_Latn_FR', ['fr_Latn_FR', 'fr_Latn', 'fr_FR', 'fr']],
            ['fr_FR', ['fr', '', 'FR'], 'fr_FR', ['fr_FR', 'fr']],
            ['ZH_hans', ['zh', 'Hans', null], 'zh_Hans', [0 => 'zh_Hans', 2 => 'zh']],
            ['i-CHEROKEE', ['cherokee', null, null], 'cherokee', ['cherokee']],
            ['EN', ['en', null, null], 'en', ['en']],
            ['0', ['0', null, null], '', [0 => '', 3 => '0']],
            ['', ['', null, null], '', ['']],
            ["FR_\xff", ['fr', '', ''], 'fr', ['fr']],
            ["EN\n", ['en', null, null], 'en', ['en']],
            ['abcd', ['abcd', null, null], 'abcd', ['abcd']],
            ["F\xff_R", ["f\xff-r", null, null], "f\xff-r", ["f\xff-r"]],
        ];
    }

    public function testLanguagesKeepSparseKeysCacheAndNativeParsingPath()
    {
        $headers = new class(['Accept-Language' => 'fr-FR, fr_fr;q=0.9, zh-Hans-TW;q=0.8, en;q=0.7']) extends HeaderBag {
            public array $frames = [];

            public function get(string $key, ?string $default = null): ?string
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return parent::get($key, $default);
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $headers);
        self::assertSame([0 => 'fr_FR', 2 => 'zh_Hans_TW', 3 => 'en'], $request->getLanguages());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_languages', $headers->frames, true));
        $headers->set('Accept-Language', 'de');
        self::assertSame([0 => 'fr_FR', 2 => 'zh_Hans_TW', 3 => 'en'], $request->getLanguages());
        $request->initialize(server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);
        self::assertSame(['de'], $request->getLanguages());
    }

    #[DataProvider('provideLanguagePreference')]
    public function testPreferredLanguageKeepsFallbackAndAvailableLocaleOrder(array $languages, ?array $locales, ?string $expected)
    {
        $request = new class extends Request {
            public array $preferred;
            public array $frames = [];

            public function getLanguages(): array
            {
                $this->frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return $this->preferred;
            }
        };
        $request->preferred = $languages;
        self::assertSame($expected, $request->getPreferredLanguage($locales));
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_preferred_language', $request->frames, true));
    }

    public static function provideLanguagePreference(): array
    {
        return [
            [['fr_Latn_FR', 'en'], ['fr_CA', 'fr_Latn_BE', 'en'], 'fr_Latn_BE'],
            [['fr'], ['fr_CA', 'fr_FR'], 'fr_CA'],
            [['zh_Hans_TW'], ['zh_Hant', 'zh_TW'], 'zh_TW'],
            [['xx'], ['DE_de', 'en'], 'de_DE'],
            [[], ['DE_de'], 'de_DE'],
            [['EN_us'], null, 'EN_us'],
            [[2 => 'fr'], [], null],
            [['0'], ['en'], 'en'],
            [['fr'], ['en', 'france'], 'en'],
        ];
    }

    public function testLocaleMappingReleasesInputBeforeReadingPreferredLanguageReferences()
    {
        $language = 'en';
        $released = [];
        $request = new class($language) extends Request {
            public function __construct(private string &$language)
            {
                parent::__construct();
            }

            public function getLanguages(): array
            {
                return [&$this->language];
            }
        };
        self::assertSame('fr', $request->getPreferredLanguage([new class($language, $released) implements Stringable {
            public function __construct(private string &$language, private array &$released)
            {
            }

            public function __toString(): string
            {
                return 'de';
            }

            public function __destruct()
            {
                $this->language = 'fr';
                $this->released[] = true;
            }
        }, 'en', 'fr']));
        self::assertSame([true], $released);
    }

    public function testMissingNumericFallbackKeepsWarning()
    {
        $warnings = [];
        set_error_handler(static function (int $number, string $message) use (&$warnings) {
            $warnings[] = [$number, $message];

            return true;
        });
        try {
            self::assertNull((new Request())->getPreferredLanguage(['named' => 'fr']));
            self::assertSame([[\E_WARNING, 'Undefined array key 0']], $warnings);
        } finally {
            restore_error_handler();
        }
    }

    public function testNamedPreferredLanguagesKeepArrayMergeArgumentError()
    {
        $request = new class extends Request {
            public function getLanguages(): array
            {
                return ['named' => 'fr'];
            }
        };
        $this->expectException(ArgumentCountError::class);
        $this->expectExceptionMessage('array_merge() does not accept unknown named parameters');
        $request->getPreferredLanguage(['fr']);
    }

    public function testComponentParsingKeepsPcreLimitFailureAndErrorState()
    {
        $limit = ini_set('pcre.backtrack_limit', '0');
        $jit = ini_set('pcre.jit', '0');
        try {
            self::assertSame(['fr-latn-fr', null, null], (new ReflectionMethod(Request::class, 'getLanguageComponents'))->invoke(null, 'FR_Latn_FR'));
            self::assertSame(\PREG_BACKTRACK_LIMIT_ERROR, preg_last_error());
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }

    public function testLanguagesKeepPartialCacheWhenPropertyHooksRejectAppend()
    {
        $request = new class([], [], [], [], [], ['HTTP_ACCEPT_LANGUAGE' => 'fr, en;q=0.8']) extends Request {
            public array $calls = [];
            protected ?array $languages = null {
                set {
                    $this->calls[] = ['write', $value];
                    $this->languages = $value;
                }
            }
        };
        $request->calls = [];
        try {
            $request->getLanguages();
            self::fail('The hooked cache must reject indirect modification.');
        } catch (Error $error) {
            self::assertStringContainsString('::$languages is not allowed', $error->getMessage());
        }
        self::assertSame([['write', []]], $request->calls);
        self::assertSame([], (new ReflectionProperty($request, 'languages'))->getRawValue($request));
    }
}
