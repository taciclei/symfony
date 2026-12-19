<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Flash;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

function flash_record(string $kind, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$kind, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (str_starts_with($frame['function'], 'symfony_rust_flash_')) {
            $GLOBALS['observed'] = true;
        }
    }
}

function array_keys(array $values): array
{
    flash_record('keys', ('array_keys')($values));

    return ['namespace-hook'];
}

class FlashCliToken
{
    public function __destruct()
    {
        flash_record('drop');
        if ('normal-has-throw' === $GLOBALS['mode']) {
            throw new \RuntimeException('Release failed.');
        }
    }
}

trait FlashCliReads
{
    private int $step = 0;

    public function __get(string $name): mixed
    {
        $step = $this->step++;
        flash_record('read', [$name, $step]);
        $mode = $GLOBALS['mode'];
        if ('normal-has-temporary' === $mode || 'normal-has-throw' === $mode) {
            return 0 === $step ? ['item' => ['first'], 'token' => new FlashCliToken()] : ['item' => []];
        }
        if ('normal-get-release' === $mode) {
            if (2 === $step) {
                $value = new \stdClass();
                $GLOBALS['weak'] = \WeakReference::create($value);

                return ['item' => [$value]];
            }

            return ['item' => ['initial']];
        }
        $values = ['item' => 1 === $step && str_contains($mode, '-has-') ? [] : ['read-'.$step]];

        return str_starts_with($mode, 'auto-') ? ['display' => str_ends_with($mode, '-null') ? null : $values, 'new' => []] : $values;
    }
}

class FlashCliMagic extends FlashBag
{
    use FlashCliReads;
}

class AutoFlashCliMagic extends AutoExpireFlashBag
{
    use FlashCliReads;
}

$mode = $argv[1];
$calls = $warnings = [];
$observed = false;
$error = $result = $weak = null;
$data = [];
ini_set('zend.exception_ignore_args', '0');
set_error_handler(static function ($level, $message) use (&$warnings, $mode): bool {
    $warnings[] = $message;
    flash_record('warning');
    if ('normal-get-release' === $mode) {
        throw new \RuntimeException('Indirect write failed.');
    }

    return true;
});
$auto = str_starts_with($mode, 'auto-');
try {
    if (str_contains($mode, '-magic') || str_contains($mode, '-temporary') || str_contains($mode, '-throw') || str_contains($mode, '-release') || 'auto-peek-all-null' === $mode) {
        $bag = $auto ? new AutoFlashCliMagic() : new FlashCliMagic();
        \Closure::bind(static function ($bag): void { unset($bag->flashes); }, null, $auto ? AutoExpireFlashBag::class : FlashBag::class)($bag);
        $method = str_contains($mode, '-peek-all-') ? 'peekAll' : (str_contains($mode, '-peek-') ? 'peek' : (str_contains($mode, '-get-') ? 'get' : 'has'));
        $result = 'peekAll' === $method ? $bag->peekAll() : $bag->$method('item');
    } elseif ('auto-has-invalid' === $mode) {
        $bag = new AutoExpireFlashBag();
        $data = ['new' => false];
        $bag->initialize($data);
        $result = $bag->has('item');
    } elseif ('auto-all-missing' === $mode) {
        $bag = new AutoExpireFlashBag();
        $bag->initialize($data);
        unset($data['display']);
        $result = $bag->all();
    } else {
        $bag = $auto ? new AutoExpireFlashBag() : new FlashBag();
        $data = $auto ? ['new' => ['item' => ['message']]] : ['item' => ['message']];
        $bag->initialize($data);
        $result = $bag->keys();
    }
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
restore_error_handler();
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'data' => $data, 'calls' => $calls, 'warnings' => $warnings, 'released' => null === $weak || null === $weak->get()], \JSON_THROW_ON_ERROR);
