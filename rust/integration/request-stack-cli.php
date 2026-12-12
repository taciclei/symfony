<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function stackProbe(string $name, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_stack_')) {
            $GLOBALS['observed'] = true;
        }
    }
}

function array_pop(array &$array): mixed
{
    stackProbe('pop', array_keys($array));
    if ('pop-throw' === $GLOBALS['mode']) {
        $array[] = new StackCliRequest('inserted');
        throw new \RuntimeException('Pop failed.');
    }
    $result = ('array_pop')($array);
    if ('pop-hook' === $GLOBALS['mode']) {
        $array[] = new StackCliRequest('inserted');
    }

    return $result;
}

class StackCliRequest extends Request
{
    public function __construct(public string $id)
    {
        parent::__construct();
        $session = new Session(new MockArraySessionStorage());
        $session->setId($id);
        $this->setSession($session);
    }

    public function hasSession(bool $skipIfUninitialized = false): bool
    {
        stackProbe('has', [$this->id, \func_num_args()]);

        return parent::hasSession($skipIfUninitialized);
    }

    public function getSession(): SessionInterface
    {
        stackProbe('session', $this->id);

        return parent::getSession();
    }
}

class StackCliMagic extends RequestStack
{
    public int $reads = 0;

    public function __construct(public array $snapshots)
    {
        \Closure::bind(function () { unset($this->requests); }, $this, RequestStack::class)();
    }

    public function __get(string $name): array
    {
        stackProbe('read', [$name, $this->reads]);

        return $this->snapshots[$this->reads++] ?? [];
    }
}

$mode = $argv[1];
$calls = $warnings = [];
$observed = false;
$first = new StackCliRequest('first');
$second = new StackCliRequest('second');
$third = new StackCliRequest('third');
$stack = null;
set_error_handler(static function ($level, $message) use (&$warnings): bool {
    stackProbe('warning');
    $warnings[] = $message;

    return true;
});
$result = $error = null;
try {
    if (str_ends_with($mode, '-magic')) {
        $stack = new StackCliMagic('empty-magic' === $mode ? [[]] : [[$first, $second], [$third, $second]]);
        $result = match ($mode) {
            'current-magic' => $stack->getCurrentRequest(),
            'parent-magic' => $stack->getParentRequest(),
            'session-magic' => $stack->getSession(),
            'pop-magic' => $stack->pop(),
            default => $stack->getMainRequest(),
        };
    } elseif ('main-missing' === $mode) {
        $stack = new RequestStack();
        (new \ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, [4 => $first]);
        $result = $stack->getMainRequest();
    } elseif ('null-index' === $mode) {
        $stack = new RequestStack();
        (new \ReflectionProperty(RequestStack::class, 'requests'))->setValue($stack, [0 => null]);
        $result = [$stack->getCurrentRequest(), $stack->getMainRequest(), $stack->getParentRequest()];
    } else {
        $stack = new RequestStack('pop-empty' === $mode ? [] : [$first, $second]);
        $result = $stack->pop();
    }
    $result = $result instanceof Request ? $result->id : ($result instanceof SessionInterface ? $result->getId() : $result);
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
restore_error_handler();
$remaining = null;
if (!$stack instanceof StackCliMagic) {
    $remaining = array_map(static fn ($request) => $request?->id, (new \ReflectionProperty(RequestStack::class, 'requests'))->getValue($stack));
}
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'calls' => $calls, 'warnings' => $warnings, 'remaining' => $remaining], \JSON_THROW_ON_ERROR);
