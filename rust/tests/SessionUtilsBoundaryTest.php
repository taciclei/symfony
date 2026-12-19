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
use Symfony\Component\HttpFoundation\Session\SessionUtils;

final class SessionUtilsBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__.'/Fixtures/SessionUtilsFunctions.php';
        $GLOBALS['session_utils_boundary'] = ['headers' => [], 'calls' => [], 'native' => false, 'masked' => false, 'public_masked' => false];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['session_utils_boundary']);
    }

    public static function provideHeaders(): array
    {
        return [
            [[], 'SID', 'token', null, []],
            [['X-Test: value'], 'SID', 'token', null, []],
            [['Set-Cookie: SID=token; Path=/'], 'SID', 'token', 'Set-Cookie: SID=token; Path=/', []],
            [['Set-Cookie: SID=old; Path=/'], 'SID', 'token', 'Set-Cookie: SID=old; Path=/', ['Set-Cookie: SID=old; Path=/']],
            [['Set-Cookie: SID=old;', 'X-Test: value', 'Set-Cookie: SID=token;', 'Set-Cookie: Other=x;'], 'SID', 'token', 'Set-Cookie: SID=token;', ['Set-Cookie: SID=old;', 'Set-Cookie: Other=x;']],
            [['Set-Cookie: SID=token;', 'Set-Cookie: SID=old;'], 'SID', 'token', 'Set-Cookie: SID=old;', ['Set-Cookie: SID=old;']],
            [['Set-Cookie: SID=token; Path=/', 'Set-Cookie: SID=token; Path=/two'], 'SID', 'token', 'Set-Cookie: SID=token; Path=/two', []],
            [['Set-Cookie: sid=token;'], 'SID', 'token', null, []],
            [['sEt-CoOkIe: SID=token;'], 'SID', 'token', 'sEt-CoOkIe: SID=token;', []],
            [['Set-Cookie:SID=token;'], 'SID', 'token', null, []],
            [['Set-Cookie:  SID=token;'], 'SID', 'token', null, []],
            [['Set-Cookie: SID=token'], 'SID', 'token', 'Set-Cookie: SID=token', ['Set-Cookie: SID=token']],
            [['Set-Cookie: SID=token-long;'], 'SID', 'token', 'Set-Cookie: SID=token-long;', ['Set-Cookie: SID=token-long;']],
            [['Set-Cookie: SID=;'], 'SID', '', 'Set-Cookie: SID=;', []],
            [['Set-Cookie: my+name=a%2Bb%00;'], 'my name', "a+b\0", 'Set-Cookie: my+name=a%2Bb%00;', []],
            [["Set-Cookie: \xff=token;"], "\xff", 'token', null, []],
            [["Set-Cookie: %FF=token; Path=/\x80"], "\xff", 'token', "Set-Cookie: %FF=token; Path=/\x80", []],
            [['Set-Cookie: SID=token;', 'Set-Cookie: Other=y; SameSite=Lax', 'Set-Cookie: Other=x;'], 'SID', 'token', 'Set-Cookie: SID=token;', ['Set-Cookie: Other=y; SameSite=Lax', 'Set-Cookie: Other=x;']],
            [['Set-Cookie:', 'Set-Cookie: SID=token;'], 'SID', 'token', 'Set-Cookie: SID=token;', ['Set-Cookie:']],
        ];
    }

    #[DataProvider('provideHeaders')]
    public function testSelectsTheLastNamedCookieAndReissuesOnlyPreservedCookies(array $headers, string $name, string $id, ?string $expected, array $preserved)
    {
        $state = &$GLOBALS['session_utils_boundary'];
        $state['headers'] = $headers;
        self::assertSame($expected, SessionUtils::popSessionCookie($name, $id));
        $calls = [['list', []]];
        if (null !== $expected) {
            $calls[] = ['remove', ['Set-Cookie']];
            foreach ($preserved as $header) {
                $calls[] = ['header', [$header, false]];
            }
        }
        self::assertSame($calls, $state['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $state['native']);
        self::assertSame(extension_loaded('symfony_rust'), $state['masked']);
        self::assertTrue($state['public_masked']);
    }

    public function testTraversesPublicObjectPropertiesAndGeneratorsInOrder()
    {
        $state = &$GLOBALS['session_utils_boundary'];
        foreach ([(object) ['first' => 'Set-Cookie: Other=x;', 'second' => 'Set-Cookie: SID=token;'], (static function () {
            yield 'Set-Cookie: Other=x;';
            yield 'Set-Cookie: SID=token;';
        })()] as $headers) {
            $state['headers'] = $headers;
            $state['calls'] = [];
            self::assertSame('Set-Cookie: SID=token;', SessionUtils::popSessionCookie('SID', 'token'));
            self::assertSame([['list', []], ['remove', ['Set-Cookie']], ['header', ['Set-Cookie: Other=x;', false]]], $state['calls']);
        }
    }

    public function testStringableHeadersKeepTheirRepeatedConversionsAndReturnCoercion()
    {
        $header = new SessionUtilsBoundaryHeader('Set-Cookie: SID=token;');
        $GLOBALS['session_utils_boundary']['headers'] = [$header];
        self::assertSame('Set-Cookie: SID=token;', SessionUtils::popSessionCookie('SID', 'token'));
        self::assertSame(4, $header->casts);
    }

    public function testLaterReferencesStayLiveDuringEarlierHeaderConversion()
    {
        $later = 'Set-Cookie: SID=old;';
        $header = new SessionUtilsBoundaryHeader('Set-Cookie: Other=x;');
        $header->hook = static function () use (&$later) { $later = 'Set-Cookie: SID=token;'; };
        $state = &$GLOBALS['session_utils_boundary'];
        $state['headers'] = [$header, &$later];
        self::assertSame('Set-Cookie: SID=token;', SessionUtils::popSessionCookie('SID', 'token'));
        self::assertSame([['list', []], ['remove', ['Set-Cookie']], ['header', [$header, false]]], $state['calls']);
        self::assertSame(2, $header->casts);
    }

    public function testReplacingTheSourceDoesNotReplaceTheActiveSnapshot()
    {
        $header = new SessionUtilsBoundaryHeader('Set-Cookie: Other=x;');
        $header->hook = static function () { $GLOBALS['session_utils_boundary']['headers'] = ['Set-Cookie: SID=new;']; };
        $state = &$GLOBALS['session_utils_boundary'];
        $state['headers'] = [$header, 'Set-Cookie: SID=old;'];
        self::assertSame('Set-Cookie: SID=old;', SessionUtils::popSessionCookie('SID', 'token'));
        self::assertSame([['list', []], ['remove', ['Set-Cookie']], ['header', [$header, false]], ['header', ['Set-Cookie: SID=old;', false]]], $state['calls']);
    }

    public function testRemovalFailureStopsReissueAndMasksSensitiveArguments()
    {
        $old = ini_set('zend.exception_ignore_args', '0');
        $state = &$GLOBALS['session_utils_boundary'];
        $state['headers'] = ['Set-Cookie: Other=x;', 'Set-Cookie: SID=private-token;'];
        $state['remove_hook'] = static function () { throw new RuntimeException('remove failed'); };
        try {
            try {
                SessionUtils::popSessionCookie('SID', 'private-token');
                self::fail('Expected failure.');
            } catch (RuntimeException $error) {
                self::assertSame('remove failed', $error->getMessage());
                self::assertStringNotContainsString('private-token', $error->getTraceAsString());
                $frames = array_values(array_filter($error->getTrace(), static fn ($frame) => 'symfony_rust_session_cookie' === $frame['function']));
                self::assertSame(extension_loaded('symfony_rust') ? 1 : 0, count($frames));
                self::assertTrue(!$frames || $frames[0]['args'][0] instanceof SensitiveParameterValue);
            }
            self::assertSame([['list', []], ['remove', ['Set-Cookie']]], $state['calls']);
        } finally {
            ini_set('zend.exception_ignore_args', $old);
        }
    }

    public function testHeaderFailureKeepsEarlierReissues()
    {
        $state = &$GLOBALS['session_utils_boundary'];
        $state['headers'] = ['Set-Cookie: First=x;', 'Set-Cookie: Second=y;', 'Set-Cookie: SID=token;', 'Set-Cookie: Last=z;'];
        $state['header_hook'] = static function ($header) {
            if ('Set-Cookie: Second=y;' === $header) {
                throw new RuntimeException('header failed');
            }
        };
        try {
            SessionUtils::popSessionCookie('SID', 'token');
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('header failed', $error->getMessage());
        }
        self::assertSame([['list', []], ['remove', ['Set-Cookie']], ['header', ['Set-Cookie: First=x;', false]], ['header', ['Set-Cookie: Second=y;', false]]], $state['calls']);
    }

    public function testRemovalCanReenterWithoutChangingTheOuterSelection()
    {
        $state = &$GLOBALS['session_utils_boundary'];
        $state['headers'] = ['Set-Cookie: Other=x;', 'Set-Cookie: SID=token;'];
        $nested = null;
        $state['remove_hook'] = static function () use (&$state, &$nested) {
            unset($state['remove_hook']);
            $state['headers'] = ['Set-Cookie: SID=inner;'];
            $nested = SessionUtils::popSessionCookie('SID', 'inner');
        };
        self::assertSame('Set-Cookie: SID=token;', SessionUtils::popSessionCookie('SID', 'token'));
        self::assertSame('Set-Cookie: SID=inner;', $nested);
        self::assertSame([['list', []], ['remove', ['Set-Cookie']], ['list', []], ['remove', ['Set-Cookie']], ['header', ['Set-Cookie: Other=x;', false]]], $state['calls']);
    }

    public function testPublicSensitiveParameterMetadataIsUnchanged()
    {
        $method = new ReflectionMethod(SessionUtils::class, 'popSessionCookie');
        self::assertSame([SensitiveParameter::class], array_map(static fn ($attribute) => $attribute->getName(), $method->getParameters()[1]->getAttributes()));
        self::assertSame('?string', (string) $method->getReturnType());
    }
}

class SessionUtilsBoundaryHeader implements Stringable
{
    public int $casts = 0;
    public ?Closure $hook = null;

    public function __construct(private string $value)
    {
    }

    public function __toString(): string
    {
        ++$this->casts;
        ($this->hook ?? static function () {})();

        return $this->value;
    }
}
