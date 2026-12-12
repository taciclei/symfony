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

function ipProbe(string $name, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if ($GLOBALS['target'] === $frame['function']) {
            $GLOBALS['observed'] = true;
        }
    }
}
function filter_var(mixed $value, int $filter = \FILTER_DEFAULT, array|int $options = 0): mixed
{
    ipProbe('filter', [$value, $options]);

    return ('filter_var')($value, $filter, $options);
}
function ip2long(string $value): int|false
{
    ipProbe('number', $value);
    $count = $GLOBALS['numbers'][$value] = ($GLOBALS['numbers'][$value] ?? 0) + 1;
    if ('v4-changing' === $GLOBALS['mode'] && '2.3.4.5' === $value && 2 === $count) {
        return ('ip2long')('1.2.3.4');
    }
    if ('v4-second-false' === $GLOBALS['mode'] && '2.3.4.5' === $value && 2 === $count) {
        return false;
    }
    if ('v4-signed' === $GLOBALS['mode']) {
        return '1.2.3.4' === $value ? -1 : -4294967296;
    }

    return ('ip2long')($value);
}
function inet_pton(string $value): string|false
{
    ipProbe('pack', [$value, (bool) (error_reporting() & \E_USER_WARNING)]);
    if ('v6-pack-false' === $GLOBALS['mode'] && '::2' === $value) {
        trigger_error('pack failed', \E_USER_WARNING);

        return false;
    }
    if ('v6-short' === $GLOBALS['mode']) {
        return "\0\0\0\0";
    }
    if ('anonymize-mask-false' === $GLOBALS['mode'] && '1.2.3.4' !== $value) {
        return false;
    }

    return ('inet_pton')($value);
}
function inet_ntop(string $value): string|false
{
    ipProbe('render', bin2hex($value));
    if (\in_array($GLOBALS['mode'], ['mapped-render-false', 'anonymize-render-false'], true)) {
        return false;
    }
    if ('embedded-zero' === $GLOBALS['mode']) {
        return '0';
    }

    return ('inet_ntop')($value);
}
function unpack(string $format, string $value, int $offset = 0): array|false
{
    ipProbe('words', [$format, bin2hex($value)]);
    if ('v6-zero-lifetime' === $GLOBALS['mode']) {
        return [new class {
            public function __destruct()
            {
                ipProbe('drop', array_keys((new \ReflectionProperty(IpUtils::class, 'checkedIps'))->getValue()));
            }
        }];
    }

    return ('unpack')($format, $value, $offset);
}

require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $argv[1];
$calls = $warnings = $numbers = [];
$observed = false;
$target = 'symfony_rust_ip_'.match (true) {
    str_starts_with($mode, 'v4-') => 'check_4',
    str_starts_with($mode, 'v6-') => 'check_6',
    str_starts_with($mode, 'anonymize-') => 'anonymize',
    str_starts_with($mode, 'embedded-') => 'embedded',
    'private' === $mode => 'private',
    default => 'check',
};
set_error_handler(static function ($level, $message) use (&$warnings): bool {
    $warnings[] = [$message, (bool) (error_reporting() & $level)];

    return true;
});
$result = $error = null;
try {
    if (str_starts_with($mode, 'v4-')) {
        $suffix = match ($mode) {
            'v4-zero' => '0', 'v4-double-zero' => '00', 'v4-invalid-mask' => '+1', default => '32',
        };
        $request = 'v4-second-false' === $mode ? '0.0.0.0' : '1.2.3.4';
        $result = IpUtils::checkIp4($request, '2.3.4.5/'.$suffix);
        if ('v4-warm' === $mode) {
            $result = [$result, IpUtils::checkIp4($request, '2.3.4.5/'.$suffix)];
        }
    } elseif (str_starts_with($mode, 'v6-')) {
        $suffix = match ($mode) {
            'v6-zero', 'v6-zero-lifetime' => '0', 'v6-double-zero' => '00', 'v6-invalid-mask' => '64.0', default => '128',
        };
        $result = IpUtils::checkIp6('::1', '::2/'.$suffix);
    } elseif (str_starts_with($mode, 'embedded-')) {
        $value = match ($mode) {
            'embedded-teredo' => '2001:0:4136:e378:8000:63bf:f7f7:f7f7', 'embedded-6to4' => '2002:808:808::1', 'embedded-nat64' => '64:ff9b::808:808', 'embedded-compatible' => '::8.8.8.8', default => '::ffff:8.8.8.8',
        };
        $result = (new \ReflectionMethod(IpUtils::class, 'getEmbeddedIp4'))->invoke(null, $value);
    } elseif (str_starts_with($mode, 'anonymize-')) {
        $value = match ($mode) {
            'anonymize-invalid' => 'bad', 'anonymize-mask-false' => '1.2.3.4', 'anonymize-mapped' => '[::ffff:1.2.3.4%eth0]', default => '[1.2.3.4%eth0]',
        };
        $result = IpUtils::anonymize($value);
    } elseif ('private' === $mode) {
        $result = IpUtils::isPrivateIp('64:ff9b::808:808');
    } else {
        $result = IpUtils::checkIp('::ffff:10.2.3.4', ['10.0.0.0/8']);
    }
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
restore_error_handler();
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'calls' => $calls, 'warnings' => $warnings], \JSON_THROW_ON_ERROR);
