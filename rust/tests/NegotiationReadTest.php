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

final class NegotiationReadTest extends TestCase
{
    #[DataProvider('provideLanguages')]
    public function testLanguageChoiceAndCacheOrder(string $header, array $list, ?array $locales, ?string $expected)
    {
        foreach ([true, false] as $choiceFirst) {
            $request = new Request(server: ['HTTP_ACCEPT_LANGUAGE' => $header]);
            if ($choiceFirst) {
                self::assertSame($expected, $request->getPreferredLanguage($locales));
            }
            self::assertSame($list, $request->getLanguages());
            $request->headers->set('Accept-Language', 'it-IT');
            self::assertSame($expected, $request->getPreferredLanguage($locales));
            self::assertSame($list[0] ?? null, $request->getPreferredLanguage());
            self::assertSame($list, $request->getLanguages());
            self::assertSame(['it_IT'], $request->duplicate()->getLanguages());
        }
    }

    public static function provideLanguages(): iterable
    {
        yield ['', [], null, null];
        yield ['', [], ['DE-de', 'en'], 'de_DE'];
        yield ['fr-CA, fr_CA, en', [0 => 'fr_CA', 2 => 'en'], ['en', 'fr-FR'], 'fr_FR'];
        yield ['de;q=0.1, en;q=0.90, fr;q=0.9', ['en', 'fr', 'de'], [], 'en'];
        yield ['es;q=0.02, fr;q=0.021, en;q=0', ['fr', 'es', 'en'], ['de', 'en'], 'en'];
        yield ['zh-Hant-TW', ['zh_Hant_TW'], ['zh-TW', 'zh-Hant-CN'], 'zh_Hant_CN'];
        yield ['zh-Hant-TW', ['zh_Hant_TW'], ['zh-Hant', 'zh-Hant-TW'], 'zh_Hant_TW'];
        yield ['zh-Hant-TW', ['zh_Hant_TW'], ['zh-Hans', 'zh-TW'], 'zh_TW'];
        yield ['zh, en', ['zh', 'en'], ['zh-Hant', 'zh-CN'], 'zh_Hant'];
        yield ['fr-FR', ['fr_FR'], ['fr-Latn-FR', 'fr-FR'], 'fr_FR'];
        yield ['fil-PH', ['fil_PH'], ['it', 'fi', 'fil'], 'fil'];
        yield ['i-Cherokee, en-GB', ['cherokee', 'en_GB'], ['en', 'i-cherokee'], 'cherokee'];
        yield ['en-US-x-example', ['en_US'], ['de', 'en'], 'en'];
        yield ['*', ['*'], ['en-uk', 'fr'], 'en_UK'];
        yield ['fr', ['fr'], array_merge(array_fill(0, 64, 'en'), ['fr-FR']), 'fr_FR'];
        yield ['fr', ['fr'], [2 => 'de', 4 => 'fr'], 'fr'];
    }

    public function testHeaderCacheRemainsLinkedToAnExternalReference()
    {
        $request = new Request(server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US']);
        $cache = null;
        $bind = Closure::bind(static function (Request $request, &$cache): void {
            $request->languages = &$cache;
        }, null, Request::class);
        $bind($request, $cache);
        self::assertSame('en', $request->getPreferredLanguage(['de', 'en']));
        self::assertSame(['en_US'], $cache);
        $cache = ['fr'];
        self::assertSame('fr', $request->getPreferredLanguage());
        $request->initialize(server: ['HTTP_ACCEPT_LANGUAGE' => 'pt-br']);
        self::assertNull($cache);
        self::assertSame(['pt_BR'], $request->getLanguages());
        self::assertSame($cache, $request->getLanguages());
    }

    public function testAThrowingLocaleSeesPublishedLanguagesAndLeavesThemCached()
    {
        $request = new Request(server: ['HTTP_ACCEPT_LANGUAGE' => 'de-AT,fr']);
        $locale = new class($request) implements Stringable {
            public array $seen = [];

            public function __construct(private Request $request)
            {
            }

            public function __toString(): string
            {
                $this->seen = (new ReflectionProperty(Request::class, 'languages'))->getValue($this->request);
                $this->request->headers->set('Accept-Language', 'it');
                throw new RuntimeException('Locale conversion failed.');
            }
        };
        try {
            $request->getPreferredLanguage(['de', $locale]);
            self::fail('Every available locale must be mapped before selection.');
        } catch (RuntimeException $error) {
            self::assertSame('Locale conversion failed.', $error->getMessage());
        }
        self::assertSame(['de_AT', 'fr'], $locale->seen);
        self::assertSame('de_AT', $request->getPreferredLanguage());
    }

    #[DataProvider('provideSafePreferences')]
    public function testSafePreferenceIsCaseSensitiveAndCachedAcrossInitialization(string $https, string $prefer, bool $expected)
    {
        $request = new Request(server: ['HTTPS' => $https, 'HTTP_PREFER' => $prefer]);
        self::assertSame($expected, $request->preferSafeContent());
        $request->headers->set('Prefer', $expected ? 'respond-async' : 'safe');
        self::assertSame($expected, $request->preferSafeContent());
        $request->initialize(server: ['HTTPS' => 'on', 'HTTP_PREFER' => $expected ? 'other' : 'safe']);
        self::assertSame($expected, $request->preferSafeContent());
    }

    public static function provideSafePreferences(): iterable
    {
        yield ['on', 'safe', true];
        yield ['on', 'respond-async, safe; q=0', true];
        yield ['on', 'SAFE', false];
        yield ['on', 'safe;mode=on', false];
        yield ['on', 'safe, safe;q=0.1', true];
        yield ['off', 'safe', false];
        yield ['0', 'safe', false];
        yield ['on', '', false];
    }

    public function testTrustedProxySecurityIsResolvedBeforeReadingPrefer()
    {
        $proxies = Request::getTrustedProxies();
        $mask = Request::getTrustedHeaderSet();
        try {
            Request::setTrustedProxies(['192.0.2.1'], Request::HEADER_X_FORWARDED_PROTO);
            $server = ['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_PREFER' => 'safe'];
            self::assertFalse((new Request(server: $server + ['REMOTE_ADDR' => '192.0.2.2']))->preferSafeContent());
            self::assertTrue((new Request(server: $server + ['REMOTE_ADDR' => '192.0.2.1']))->preferSafeContent());
        } finally {
            Request::setTrustedProxies($proxies, $mask);
        }
    }

    #[DataProvider('provideCacheFields')]
    public function testCacheReadsUseCurrentDirectivesAndTheFirstPragma(array $fields, bool $expected)
    {
        $request = new Request();
        $request->headers = new HeaderBag($fields);
        self::assertSame($expected, $request->isNoCache());
        $request->headers->remove('Cache-Control');
        $request->headers->set('Pragma', ['private', 'no-cache']);
        self::assertFalse($request->isNoCache());
        $request->headers->set('Pragma', ['no-cache', 'private']);
        self::assertTrue($request->isNoCache());
        $request->headers->remove('Pragma');
        self::assertFalse($request->isNoCache());
    }

    public static function provideCacheFields(): iterable
    {
        yield [[], false];
        yield [['Cache_Control' => 'PRIVATE, NO-CACHE, max-age=3'], true];
        yield [['Cache-Control' => 'no-cache=""'], true];
        yield [['Cache-Control' => 'private', 'Pragma' => 'no-cache'], true];
        yield [['Cache-Control' => 'no-cache', 'Cache_Control' => 'private'], false];
        yield [['Cache-Control' => ['private', 'no-cache']], true];
        yield [['Cache-Control' => 'max-age=0'], false];
        yield [['Pragma' => 'NO-CACHE'], false];
    }

    public function testCacheControlDuringHeaderInitializationKeepsOrderAndStringValues()
    {
        $bag = new HeaderBag(['A' => 'first', 'Cache_Control' => 'private, max-age=002, no-cache', 'B' => 'last']);
        self::assertSame(['a', 'cache-control', 'b'], array_keys($bag->all()));
        self::assertSame('002', $bag->getCacheControlDirective('max-age'));
        self::assertTrue($bag->hasCacheControlDirective('private'));
        $bag->__construct(['Cache-Control' => 'public']);
        self::assertTrue($bag->hasCacheControlDirective('public'));
        self::assertFalse($bag->hasCacheControlDirective('private'));
        self::assertSame('first', $bag->get('a'));
    }
}
