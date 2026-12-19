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

function array_shift(array &$parts): mixed
{
    $GLOBALS['observed'] = $GLOBALS['observed'] || \in_array('symfony_rust_accept_item_parse', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

    return ('array_shift')($parts);
}

$loader = require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$observed = false;
$error = null;
$item = AcceptHeaderItem::fromString('text/plain;q=0.5;name="a b"');
if ('precision' === $mode) {
    ini_set('precision', '3');
    $item->setQuality(-\INF);
} elseif ('nan' === $mode) {
    $item->setQuality(\NAN);
} elseif ('failure' === $mode) {
    try {
        $item->__construct('new', ['q' => '0.25', 'first' => 'yes', 'bad' => []]);
    } catch (\TypeError $exception) {
        $error = $exception::class;
    }
} elseif ('sorted' === $mode) {
    $header = new AcceptHeader([$item, new AcceptHeaderItem('application/json', ['q' => '0.9'])]);
    $header->all();
}
$response = new Response('sorted' === $mode ? (string) $header : (string) $item);
$response->headers->set('Date', 'Wed, 21 Oct 2015 07:28:00 GMT');
$response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
$response->headers->set('Cache-Control', 'private, max-age=0');
if ($error) {
    $response->headers->set('X-Recovered', 'yes');
}
$response->send(false);
file_put_contents($_SERVER['SYMFONY_ACCEPT_ITEM_FILE'], json_encode(['pid' => getmypid(), 'native' => \extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'error' => $error], \JSON_THROW_ON_ERROR));
