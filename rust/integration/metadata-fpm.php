<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

class MetadataFpmClock implements ClockInterface
{
    public array $calls = [];
    public bool $fail = false;

    public function __construct(public int $value)
    {
    }

    public function now(): DateTimeImmutable
    {
        $native = (bool) array_filter(array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), static fn ($name) => str_starts_with($name, 'symfony_rust_metadata_'));
        $this->calls[] = [$this->value, $this->fail, $native];
        if ($this->fail) {
            throw new RuntimeException('Metadata clock failed.');
        }

        return new DateTimeImmutable('@'.$this->value);
    }
}

$mode = $_SERVER['HTTP_X_CASE'];
$clock = new MetadataFpmClock(match ($mode) {
    'seed' => 100, 'young' => 129, 'boundary' => 130, 'backward' => 120, 'explicit' => 200, 'rotate' => 230, 'throw' => 260, default => 294,
});
$metadata = new MetadataBag('_sf2_meta', 30, null, $clock);
$storage = new NativeSessionStorage(['name' => 'METAID', 'save_path' => $_SERVER['SYMFONY_METADATA_PATH'], 'cache_limiter' => '', 'cookie_lifetime' => 73, 'use_strict_mode' => true], null, $metadata);
$session = new Session($storage);
$session->start();
$beforeId = $session->getId();
$initial = [$_SESSION['_sf2_meta'], $metadata->getLastUsed()];
$count = $session->get('step', 0) + 1;
$session->set('step', $count);
$error = $failed = null;
if ('explicit' === $mode) {
    $metadata->stampNew(0);
} elseif ('rotate' === $mode) {
    $session->migrate(true, 120);
} elseif ('throw' === $mode) {
    $clock->fail = true;
    try {
        $metadata->stampNew(40);
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    $failed = [$_SESSION['_sf2_meta'], $metadata->getLastUsed()];
    $clock->fail = false;
    $clock->value = 265;
    $metadata->stampNew(40);
}
$final = [$_SESSION['_sf2_meta'], $metadata->getLastUsed()];
$identifier = $session->getId();
$session->save();
header('Content-Type: application/json');
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'id' => $identifier, 'changed' => $beforeId !== $identifier, 'initial' => $initial, 'final' => $final, 'count' => $count, 'clocks' => $clock->calls, 'error' => $error, 'failed' => $failed, 'ini' => (int) ini_get('session.cookie_lifetime'), 'closed' => \PHP_SESSION_NONE === session_status()], \JSON_THROW_ON_ERROR);
