<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

use function Symfony\Component\HttpFoundation\Session\Storage\native_session_record;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';
require dirname(__DIR__).'/tests/Fixtures/NativeSessionFunctions.php';

class NativeSessionCliStorage extends NativeSessionStorage
{
    public function __construct()
    {
        $this->saveHandler = new NativeSessionCliProxy();
        $this->metadataBag = new MetadataBag();
    }

    public function begin(): bool
    {
        return parent::start();
    }

    public function start(): bool
    {
        native_session_record('virtual_start');
        $this->started = true;

        return true;
    }

    public function save(): void
    {
        native_session_record('save');
        $this->started = false;
    }

    public function forget(string $property): void
    {
        unset($this->$property);
    }

    protected function loadSession(?array &$session = null): void
    {
        native_session_record('load');
        $this->started = true;
    }
}

class NativeSessionCliProxy extends AbstractProxy
{
    public function getSaveHandlerName(): ?string
    {
        native_session_record('handler_name');

        return 'files';
    }
}

class NativeSessionCliId implements Stringable
{
    public function __toString(): string
    {
        native_session_record('convert');
        if ('cookie-convert-throw' === $GLOBALS['mode']) {
            throw new RuntimeException('Cookie conversion failed.');
        }

        return str_repeat('a', 22);
    }

    public function __destruct()
    {
        native_session_record('cookie-drop');
        if ('cookie-drop-throw' === $GLOBALS['mode']) {
            throw new RuntimeException('Cookie release failed.');
        }
    }
}

class NativeSessionCliResult
{
    public function __destruct()
    {
        native_session_record('result-drop');
        if ('start-drop-throw' === $GLOBALS['mode']) {
            throw new RuntimeException('Start result release failed.');
        }
    }
}

$mode = $argv[1];
$state = &$GLOBALS['native_session_boundary'];
$state = ['calls' => [], 'hooks' => [], 'native' => false, 'status' => \PHP_SESSION_NONE, 'headers' => false, 'cookies' => true, 'name' => 'SID', 'create' => 'generated', 'start' => true, 'regenerate' => true];
$storage = new NativeSessionCliStorage();
$_COOKIE = [];
$error = $result = null;
$warnings = [];
ini_set('zend.exception_ignore_args', '0');
set_error_handler(static function ($type, $message) use (&$warnings) {
    $warnings[] = [$type, $message];

    return true;
});
if (str_starts_with($mode, 'missing-')) {
    $property = substr($mode, 8);
    $storage->forget($property);
    if ('saveHandler' === $property) {
        $_COOKIE['SID'] = 'bad';
    }
}
if ('empty-missing-handler' === $mode) {
    $storage->forget('saveHandler');
}
if ('cookie-array' === $mode) {
    $_COOKIE['SID'] = ['invalid'];
}
if (in_array($mode, ['cookie-object', 'cookie-load-throw', 'cookie-drop-throw', 'cookie-convert-throw'], true)) {
    $_COOKIE['SID'] = new NativeSessionCliId();
    $state['hooks']['match'] = static function () use (&$state) { $state['calls'][array_key_last($state['calls'])][1][1] = 'cookie-object'; };
    $state['hooks']['start'] = static function () {
        $_COOKIE = [];

        return true;
    };
    if ('cookie-load-throw' === $mode) {
        $state['hooks']['load'] = static function () { throw new RuntimeException('Load failed.'); };
    }
}
if (in_array($mode, ['pcre-limit', 'match-false', 'id-result'], true)) {
    $_COOKIE['SID'] = str_repeat('a', 22);
    if ('pcre-limit' === $mode) {
        ini_set('pcre.backtrack_limit', '0');
    } else {
        $state['match'] = false;
    }
    if ('id-result' === $mode) {
        $state['hooks']['id'] = static fn () => new NativeSessionCliResult();
    }
}
if (in_array($mode, ['start-object', 'start-drop-throw'], true)) {
    $state['hooks']['start'] = static fn () => new NativeSessionCliResult();
}
$regenerate = in_array($mode, ['missing-metadataBag', 'regenerate-object', 'ini-result'], true);
if ($regenerate) {
    $state['status'] = \PHP_SESSION_ACTIVE;
    if ('regenerate-object' === $mode) {
        $state['hooks']['regenerate'] = static fn () => new NativeSessionCliResult();
    }
    if ('ini-result' === $mode) {
        $state['hooks']['ini'] = static fn () => new NativeSessionCliResult();
    }
}
try {
    $result = $regenerate ? $storage->regenerate('missing-metadataBag' === $mode, 'ini-result' === $mode ? 1234567 : null) : $storage->begin();
} catch (Throwable $exception) {
    $error = [$exception::class, $exception->getMessage(), $exception->getPrevious()?->getMessage()];
}
$beforeRelease = $state['calls'];
unset($exception);
$_COOKIE = [];
restore_error_handler();
echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $state['native'], 'result' => $result, 'error' => $error, 'warnings' => $warnings, 'calls' => $beforeRelease, 'released' => $state['calls'], 'pcre' => preg_last_error()], \JSON_THROW_ON_ERROR);
