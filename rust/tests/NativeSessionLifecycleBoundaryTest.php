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
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

use function Symfony\Component\HttpFoundation\Session\Storage\native_session_record;

final class NativeSessionLifecycleBoundaryTest extends TestCase
{
    private array $cookies;

    protected function setUp(): void
    {
        require_once __DIR__.'/Fixtures/NativeSessionFunctions.php';
        $this->cookies = $_COOKIE;
        $_COOKIE = [];
        $GLOBALS['native_session_boundary'] = ['calls' => [], 'hooks' => [], 'native' => false, 'status' => \PHP_SESSION_NONE, 'headers' => false, 'cookies' => true, 'name' => 'SID', 'create' => 'generated', 'start' => true, 'regenerate' => true];
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        unset($GLOBALS['native_session_boundary']);
    }

    public static function provideIds(): array
    {
        return [[null, false], ['', false], ['0', false], [0, false], [false, false], [[], false], [str_repeat('a', 21), true], [str_repeat('a', 22), false], [str_repeat('A0,-', 62).'ab', false], [str_repeat('a', 251), true], [str_repeat('a', 22)."\n", false], [str_repeat('a', 22)."\r\n", true], [str_repeat('a', 21).'_', true], ["bad\xff", true]];
    }

    #[DataProvider('provideIds')]
    public function testStartPreservesCookieTruthinessAndPhpRegexSemantics(mixed $id, bool $replace)
    {
        $storage = new NativeLifecycleStorage();
        $_COOKIE['SID'] = $id;
        self::assertTrue($storage->begin());
        $calls = [['status', []], ['cookies', [ini_get('session.use_cookies'), \FILTER_VALIDATE_BOOL]], ['headers', [2]], ['name', []]];
        if ($id) {
            $calls[] = ['handler_name', []];
            $calls[] = ['match', ['/^[a-zA-Z0-9,-]{22,250}$/', $id]];
        }
        if ($replace) {
            $calls[] = ['create', []];
            $calls[] = ['id', ['generated']];
        }
        $calls[] = ['start', []];
        $calls[] = ['load', [0]];
        self::assertSame($calls, $GLOBALS['native_session_boundary']['calls']);
        self::assertTrue($storage->isStarted());
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['native_session_boundary']['native']);
    }

    public function testNativeFramesMaskTheirCallbackTables()
    {
        $frames = [];
        $state = &$GLOBALS['native_session_boundary'];
        $state['hooks']['status'] = static function () use (&$frames, &$state) {
            foreach (debug_backtrace() as $frame) {
                if (in_array($frame['function'], ['symfony_rust_storage_start', 'symfony_rust_storage_regenerate'], true)) {
                    $frames[] = [$frame['function'], end($frame['args']) instanceof SensitiveParameterValue];
                }
            }

            return $state['status'];
        };
        $storage = new NativeLifecycleStorage();
        $storage->begin();
        $state['status'] = \PHP_SESSION_ACTIVE;
        $storage->regenerate();
        self::assertSame(extension_loaded('symfony_rust') ? [['symfony_rust_storage_start', true], ['symfony_rust_storage_regenerate', true]] : [], $frames);
    }

    public function testStartedGuardSkipsAllPhpSessionCalls()
    {
        $storage = new NativeLifecycleStorage();
        $storage->flags(true, true);
        self::assertTrue($storage->begin());
        self::assertSame([], $GLOBALS['native_session_boundary']['calls']);
    }

    public function testActivePhpSessionIsRejectedBeforeHeadersAndCookies()
    {
        $GLOBALS['native_session_boundary']['status'] = \PHP_SESSION_ACTIVE;
        try {
            (new NativeLifecycleStorage())->begin();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Failed to start the session: already started by PHP.', $error->getMessage());
        }
        self::assertSame([['status', []]], $GLOBALS['native_session_boundary']['calls']);
        self::assertSame(extension_loaded('symfony_rust'), $GLOBALS['native_session_boundary']['native']);
    }

    public function testStatusComparisonIsStrictAndCookieFilteringUsesTruthiness()
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['status'] = (string) \PHP_SESSION_ACTIVE;
        $state['cookies'] = '0';
        $state['headers'] = true;
        self::assertTrue((new NativeLifecycleStorage())->begin());
        self::assertSame(['status', 'cookies', 'name', 'start', 'load'], array_column($state['calls'], 0));
    }

    public function testSentHeadersFailureKeepsTheOriginalDiagnostic()
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['headers'] = true;
        try {
            (new NativeLifecycleStorage())->begin();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Failed to start the session because headers have already been sent by "output.php" at line 42.', $error->getMessage());
        }
        self::assertSame(['status', 'cookies', 'headers'], array_column($state['calls'], 0));
    }

    public function testNonFileHandlersSkipIdValidation()
    {
        $storage = new NativeLifecycleStorage();
        $storage->handler()->name = 'user';
        $_COOKIE['SID'] = 'bad';
        self::assertTrue($storage->begin());
        self::assertSame(['status', 'cookies', 'headers', 'name', 'handler_name', 'start', 'load'], array_column($GLOBALS['native_session_boundary']['calls'], 0));
    }

    public function testRawSessionHandlersSkipProxyAndRegexCalls()
    {
        $storage = new NativeLifecycleStorage();
        (new ReflectionProperty(NativeSessionStorage::class, 'saveHandler'))->setValue($storage, new Symfony\Component\HttpFoundation\Session\Storage\Handler\NullSessionHandler());
        $_COOKIE['SID'] = 'bad';
        self::assertTrue($storage->begin());
        self::assertSame(['status', 'cookies', 'headers', 'name', 'start', 'load'], array_column($GLOBALS['native_session_boundary']['calls'], 0));
    }

    public function testSessionNameCallbackPrecedesTheCookieRead()
    {
        $GLOBALS['native_session_boundary']['hooks']['name'] = static function () {
            $_COOKIE['changed'] = 'bad';

            return 'changed';
        };
        self::assertTrue((new NativeLifecycleStorage())->begin());
        self::assertSame('bad', $GLOBALS['native_session_boundary']['calls'][5][1][1]);
    }

    public function testFailedSessionStartDoesNotLoadOrPublishFlags()
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['start'] = false;
        $storage = new NativeLifecycleStorage();
        $storage->flags(false, true);
        try {
            $storage->begin();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Failed to start the session.', $error->getMessage());
        }
        self::assertSame([false, true], $storage->state());
        self::assertSame('start', array_column($state['calls'], 0)[4]);
    }

    public function testLoadFailureRetainsItsPartialState()
    {
        $storage = new NativeLifecycleStorage();
        $GLOBALS['native_session_boundary']['hooks']['load'] = static function () use ($storage) {
            $storage->flags(true, true);
            throw new RuntimeException('Load failed.');
        };
        try {
            $storage->begin();
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Load failed.', $error->getMessage());
        }
        self::assertSame([true, true], $storage->state());
    }

    public static function provideRegeneration(): array
    {
        return [[\PHP_SESSION_NONE, false, false, null, false, ['status']], [(string) \PHP_SESSION_ACTIVE, false, false, null, false, ['status']], [\PHP_SESSION_ACTIVE, true, true, 123, false, ['status', 'headers']], [\PHP_SESSION_ACTIVE, false, false, null, true, ['status', 'headers', 'regenerate']], [\PHP_SESSION_ACTIVE, false, true, null, true, ['status', 'headers', 'stamp', 'regenerate']], [\PHP_SESSION_ACTIVE, false, false, 1234567, true, ['status', 'headers', 'save', 'ini', 'virtual_start', 'regenerate']], [\PHP_SESSION_ACTIVE, false, true, 1234567, true, ['status', 'headers', 'save', 'ini', 'virtual_start', 'stamp', 'regenerate']]];
    }

    #[DataProvider('provideRegeneration')]
    public function testRegenerationPreservesGuardsAndLifetimeRestartOrder(mixed $status, bool $headers, bool $destroy, ?int $lifetime, bool $result, array $calls)
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['status'] = $status;
        $state['headers'] = $headers;
        $storage = new NativeLifecycleStorage();
        self::assertSame($result, $storage->regenerate($destroy, $lifetime));
        self::assertSame($calls, array_column($state['calls'], 0));
        if ($result) {
            self::assertSame(['regenerate', [$destroy]], end($state['calls']));
        }
        if (in_array('stamp', $calls, true)) {
            self::assertSame([['stamp', []]], array_values(array_filter($state['calls'], static fn ($call) => 'stamp' === $call[0])));
        }
        if (in_array('ini', $calls, true)) {
            self::assertSame(['ini', ['session.cookie_lifetime', $lifetime]], $state['calls'][3]);
        }
        self::assertSame(extension_loaded('symfony_rust'), $state['native']);
    }

    public function testEqualLifetimeSkipsSaveAndRestart()
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['status'] = \PHP_SESSION_ACTIVE;
        self::assertTrue((new NativeLifecycleStorage())->regenerate(false, (int) ini_get('session.cookie_lifetime')));
        self::assertSame([['status', []], ['headers', [0]], ['regenerate', [false]]], $state['calls']);
    }

    public function testRestartFailureSkipsStampAndRegeneration()
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['status'] = \PHP_SESSION_ACTIVE;
        $state['hooks']['virtual_start'] = static function () { throw new RuntimeException('Restart failed.'); };
        $storage = new NativeLifecycleStorage();
        try {
            $storage->regenerate(true, 1234567);
            self::fail('Expected failure.');
        } catch (RuntimeException $error) {
            self::assertSame('Restart failed.', $error->getMessage());
        }
        self::assertSame(['status', 'headers', 'save', 'ini', 'virtual_start'], array_column($state['calls'], 0));
        self::assertSame([false, true], $storage->state());
    }

    public function testFalseVirtualRestartDoesNotSkipRegeneration()
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['status'] = \PHP_SESSION_ACTIVE;
        $state['virtual_start'] = false;
        self::assertTrue((new NativeLifecycleStorage())->regenerate(true, 1234567));
        self::assertSame(['status', 'headers', 'save', 'ini', 'virtual_start', 'stamp', 'regenerate'], array_column($state['calls'], 0));
    }

    public function testRegenerationKeepsFalseResultsAndMetadataReplacement()
    {
        $state = &$GLOBALS['native_session_boundary'];
        $state['status'] = \PHP_SESSION_ACTIVE;
        $state['regenerate'] = '0';
        $storage = new NativeLifecycleStorage();
        $replacement = new NativeLifecycleMetadata();
        $state['hooks']['virtual_start'] = static function () use ($storage, $replacement) { $storage->setMetadataBag($replacement); };
        self::assertFalse($storage->regenerate(true, 1234567));
        self::assertSame(1, $replacement->stamps);
        self::assertSame(['status', 'headers', 'save', 'ini', 'virtual_start', 'stamp', 'regenerate'], array_column($state['calls'], 0));
    }
}

class NativeLifecycleStorage extends NativeSessionStorage
{
    public function __construct()
    {
        $this->saveHandler = new NativeLifecycleProxy();
        $this->metadataBag = new NativeLifecycleMetadata();
    }

    public function begin(): bool
    {
        return parent::start();
    }

    public function start(): bool
    {
        $result = native_session_record('virtual_start');
        $this->started = true;

        return $result ?? true;
    }

    public function save(): void
    {
        native_session_record('save');
        $this->started = false;
        $this->closed = true;
    }

    public function flags(bool $started, bool $closed): void
    {
        $this->started = $started;
        $this->closed = $closed;
    }

    public function state(): array
    {
        return [$this->started, $this->closed];
    }

    public function handler(): NativeLifecycleProxy
    {
        return $this->saveHandler;
    }

    protected function loadSession(?array &$session = null): void
    {
        native_session_record('load', [func_num_args()]);
        $this->started = true;
        $this->closed = false;
    }
}

class NativeLifecycleProxy extends AbstractProxy
{
    public string $name = 'files';

    public function getSaveHandlerName(): ?string
    {
        native_session_record('handler_name');

        return $this->name;
    }
}

class NativeLifecycleMetadata extends MetadataBag
{
    public int $stamps = 0;

    public function stampNew(?int $lifetime = null): void
    {
        native_session_record('stamp', func_get_args());
        ++$this->stamps;
    }
}
