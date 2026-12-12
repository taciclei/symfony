<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
$request = new class([], [], [], $_COOKIE, [], $_SERVER, 'body') extends Request {
    public array $frames = [];
    protected SessionInterface|Closure|null $session = null {
        get {
            $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

            return $this->session;
        }
    }
    protected string $defaultLocale = 'en' {
        set {
            $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
            $this->defaultLocale = $value;
        }
    }

    public function hasSession(bool $skipIfUninitialized = false): bool
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::hasSession($skipIfUninitialized);
    }

    public function getContent(bool $asResource = false)
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getContent($asResource);
    }
};
$initial = [$request->hasSession(), $request->hasSession(true), $request->hasPreviousSession()];
try {
    $request->getSession();
} catch (Throwable $error) {
    $missing = [$error::class, $error->getMessage()];
}
$calls = 0;
$case = (int) $_SERVER['HTTP_X_CASE'];
if (0 !== $case && 6 !== $case) {
    $request->setSessionFactory(static function () use (&$calls, $case): SessionInterface {
        if (5 === $case && 1 === ++$calls) {
            throw new RuntimeException('Factory failed.');
        }
        if (5 !== $case) {
            ++$calls;
        }

        return new Session(new NativeSessionStorage(['name' => 'RUSTSID', 'save_path' => $_SERVER['SYMFONY_SESSION_PATH'], 'cache_limiter' => '', 'use_strict_mode' => true]));
    });
}
$previous = null;
$failure = null;
try {
    $previous = $request->hasPreviousSession();
} catch (RuntimeException $error) {
    $failure = $error->getMessage();
}
$initialized = $request->hasSession(true);
$counter = null;
$id = null;
if (in_array($case, [3, 4, 5, 7], true)) {
    $session = $request->getSession();
    $counter = $session->get('counter', 0) + 1;
    $session->set('counter', $counter);
    $id = $session->getId();
    $session->save();
}
$request->setDefaultLocale('fr');
$request->setLocale('en');
$request->setDefaultLocale('de');
$request->headers->remove('Cookie');
$rendered = (string) $request;
$paths = [];
foreach (['session', 'has_session', 'previous_session', 'default_locale', 'render'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_request_'.$operation, $request->frames, true);
}
echo json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(),
    'paths' => $paths, 'initial' => $initial, 'missing' => $missing, 'previous' => $previous,
    'initialized' => $initialized, 'calls' => $calls, 'counter' => $counter, 'id' => $id, 'failure' => $failure,
    'locale' => [$request->getLocale(), $request->getDefaultLocale()],
    'render' => [str_starts_with($rendered, "GET /request-state.php HTTP/1.1\r\n"), str_ends_with($rendered, "\r\nbody"), str_contains($rendered, 'Cookie: ')],
], \JSON_THROW_ON_ERROR);
