<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Cache\Marshaller\MarshallerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\AbstractSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\ClearableSessionHandlerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MarshallingSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\MigratingSessionHandler;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
function core_handler_fpm_event(string $event): void
{
    $GLOBALS['events'][] = $event;
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_core_handler_')) {
            $GLOBALS['observed'] = true;
        }
    }
}
class CoreHandlerFpmStorage extends AbstractSessionHandler implements ClearableSessionHandlerInterface
{
    public function __construct(private string $directory, private string $name)
    {
    }

    public function open(string $path, string $name): bool
    {
        core_handler_fpm_event($this->name.'-open');

        return parent::open($path, $name);
    }

    public function close(): bool
    {
        core_handler_fpm_event($this->name.'-close');

        return true;
    }

    public function gc(int $lifetime): int|false
    {
        return 0;
    }

    public function clear(): void
    {
        core_handler_fpm_event($this->name.'-clear');
        foreach (glob($this->directory.'/sess_*') as $file) {
            unlink($file);
        }
    }

    protected function doRead(string $id): string|false
    {
        core_handler_fpm_event($this->name.'-read');
        $file = $this->directory.'/sess_'.$id;

        return is_file($file) ? file_get_contents($file) : '';
    }

    protected function doWrite(string $id, string $data): bool
    {
        core_handler_fpm_event($this->name.'-write');
        if ('failure' === $GLOBALS['mode'] && 'new' === $this->name) {
            throw new RuntimeException('New storage refused the write.');
        }

        return false !== file_put_contents($this->directory.'/sess_'.$id, $data);
    }

    protected function doDestroy(string $id): bool
    {
        core_handler_fpm_event($this->name.'-destroy');
        $file = $this->directory.'/sess_'.$id;

        return !is_file($file) || unlink($file);
    }
}
class CoreHandlerFpmCodec implements MarshallerInterface
{
    public function marshall(array $values, ?array &$failed): array
    {
        core_handler_fpm_event('encode');

        return ['data' => 'encoded:'.$values['data']];
    }

    public function unmarshall(string $value): mixed
    {
        core_handler_fpm_event('decode');
        if (!str_starts_with($value, 'encoded:')) {
            throw new DomainException('No encoded session.');
        }

        return substr($value, 8);
    }
}
$mode = $_SERVER['HTTP_X_CASE'];
$path = $_SERVER['SYMFONY_CORE_HANDLER_PATH'];
$events = [];
$observed = false;
$error = null;
ini_set('session.cache_limiter', '0');
ini_set('session.gc_probability', '0');
ini_set('session.use_strict_mode', '1');
ini_set('session.lazy_write', '1');
session_name('COREID');
session_set_cookie_params(['path' => '/core', 'httponly' => true, 'samesite' => 'Lax']);
$handler = new MigratingSessionHandler(new MarshallingSessionHandler(new CoreHandlerFpmStorage($path.'/current', 'current'), new CoreHandlerFpmCodec()), new MarshallingSessionHandler(new CoreHandlerFpmStorage($path.'/new', 'new'), new CoreHandlerFpmCodec()));
session_set_save_handler($handler, true);
session_start();
$initial = $_SESSION['count'] ?? 0;
if ('regenerate' === $mode) {
    session_regenerate_id(true);
}
if ('unchanged' !== $mode) {
    $_SESSION['count'] = $initial + 1;
}
$count = $_SESSION['count'];
$id = session_id();
if ('clear' === $mode) {
    $_SESSION = [];
    $handler->clear();
}
try {
    session_write_close();
} catch (RuntimeException $exception) {
    $error = $exception->getMessage();
}
echo json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'authoritative' => $loader->isClassMapAuthoritative(), 'initial' => $initial, 'count' => $count, 'id' => $id, 'closed' => \PHP_SESSION_ACTIVE !== session_status(), 'events' => $events, 'error' => $error], \JSON_THROW_ON_ERROR);
