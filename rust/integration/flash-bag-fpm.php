<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Session\Flash\AutoExpireFlashBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

trait FlashFpmPresence
{
    public function has(string $type): bool
    {
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_flash_')) {
                $GLOBALS['observed'] = true;
            }
        }
        if ('explode' === $type) {
            $this->add('recovered', 'after-failure');
            throw new RuntimeException('Presence failed.');
        }

        return parent::has($type);
    }
}

class FlashFpmBag extends FlashBag
{
    use FlashFpmPresence;
}

class AutoFlashFpmBag extends AutoExpireFlashBag
{
    use FlashFpmPresence;
}

$auto = 'auto' === $_SERVER['HTTP_X_BAG'];
$mode = $_SERVER['HTTP_X_CASE'];
$observed = false;
$error = null;
$session = new Session(new NativeSessionStorage(['name' => 'FLASHID', 'save_path' => $_SERVER['SYMFONY_FLASH_PATH'], 'cache_limiter' => '', 'use_strict_mode' => true]), null, $auto ? new AutoFlashFpmBag('_flash_probe') : new FlashFpmBag('_flash_probe'));
$session->start();
$session->set('keep', true);
$bag = $session->getFlashBag();
$initial = $bag->peekAll();
$bag->peek('probe');
if ('seed' === $mode) {
    $bag->add('notice', 'first');
    $bag->set('empty', []);
    $result = $bag->peekAll();
} elseif ('read' === $mode) {
    $result = [$bag->peek('notice'), $bag->get('notice'), $bag->get('notice', ['default']), $bag->has('empty')];
    $bag->add('next', 'second');
} elseif ('expire' === $mode) {
    $result = $bag->peek('next');
    $bag->add('last', 'third');
} elseif ('consume' === $mode) {
    $result = $bag->all();
} elseif ('failure' === $mode) {
    try {
        $bag->get('explode');
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    $result = $bag->peekAll();
} elseif ('recovery' === $mode) {
    $result = [$bag->get('recovered'), $bag->all()];
} else {
    $result = [$bag->peek('recovered', ['missing']), $bag->clear()];
}
$stored = $_SESSION['_flash_probe'];
$identifier = $session->getId();
$session->save();
header('Content-Type: application/json');
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'id' => $identifier, 'initial' => $initial, 'result' => $result, 'stored' => $stored, 'error' => $error, 'closed' => \PHP_SESSION_NONE === session_status()], \JSON_THROW_ON_ERROR);
