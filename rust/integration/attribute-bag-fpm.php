<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

class AttributeFpmValue
{
    public static bool $fail = false;

    public function __construct(public int $number)
    {
    }

    public function __serialize(): array
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_attribute_')) {
                $GLOBALS['observed'] = true;
            }
        }
        if (self::$fail && 8 === $this->number) {
            throw new RuntimeException('Encode failed.');
        }

        return ['number' => $this->number];
    }

    public function __unserialize(array $data): void
    {
        $this->number = $data['number'];
    }
}

$mode = $_SERVER['HTTP_X_CASE'];
$observed = false;
$notices = [];
$error = null;
set_error_handler(static function ($level, $message) use (&$notices): bool {
    if (\E_USER_DEPRECATED !== $level) {
        return false;
    }
    $notices[] = $message;

    return true;
});
$bag = new AttributeBag('_attribute_probe', !in_array($mode, ['debug', 'recovery'], true), true);
$session = new Session(new NativeSessionStorage(['name' => 'ATTRSID', 'save_path' => $_SERVER['SYMFONY_ATTRIBUTE_PATH'], 'cache_limiter' => '', 'use_strict_mode' => true]), $bag);
$session->start();
$initial = array_keys($_SESSION['_attribute_probe']);
if ('seed' === $mode) {
    $value = new AttributeFpmValue(1);
    $session->set('item', $value);
    $value->number = 2;
    $result = [$session->get('item')->number, $_SESSION['_attribute_probe']['item']->number, $session->get('item') === $value];
} elseif ('read' === $mode) {
    $value = $session->get('item');
    $before = $value->number;
    $value->number = 3;
    $result = [$before, $session->get('item')->number, $_SESSION['_attribute_probe']['item']->number, $session->all()['item'] === $value];
} elseif ('write' === $mode) {
    $value = $session->get('item');
    $value->number = 4;
    $session->set('item', $value);
    $value->number = 5;
    $result = [$session->get('item')->number, $_SESSION['_attribute_probe']['item']->number];
} elseif ('debug' === $mode) {
    $value = $session->get('item');
    $before = $value->number;
    $value->number = 6;
    $session->save();
    $bag->reportChangesWithoutSet();
    $result = [$before, $value->number];
} elseif ('failure' === $mode) {
    AttributeFpmValue::$fail = true;
    try {
        $session->replace(['first' => new AttributeFpmValue(7), 'bad' => new AttributeFpmValue(8), 'never' => 9]);
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    AttributeFpmValue::$fail = false;
    $result = [array_keys($session->all()), $session->get('first')->number];
} elseif ('remove' === $mode) {
    $session->get('first')->number = 9;
    $result = [$session->remove('first')->number, $session->all(), $session->has('first')];
} elseif ('clear' === $mode) {
    $session->set('0', new AttributeFpmValue(10));
    $session->set('keep', new AttributeFpmValue(11));
    $session->get('0')->number = 12;
    $removed = $bag->clear();
    $result = [array_keys($removed), $removed[0]->number, $removed['keep']->number, $session->all()];
} else {
    $session->set('item', new AttributeFpmValue(13));
    $result = [!$initial, $session->get('item')->number, $_SESSION['_attribute_probe']['item']->number];
}
$identifier = $session->getId();
$stored = array_map(static fn ($value) => $value->number, $_SESSION['_attribute_probe']);
$session->save();
restore_error_handler();
header('Content-Type: application/json');
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'id' => $identifier, 'initial' => $initial, 'result' => $result, 'stored' => $stored, 'notices' => $notices, 'error' => $error, 'closed' => \PHP_SESSION_NONE === session_status()], \JSON_THROW_ON_ERROR);
