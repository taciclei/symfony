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

function ksort(array &$values, int $flags = \SORT_REGULAR): bool
{
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if ('symfony_rust_accept_header_canonical' === $frame['function']) {
            $GLOBALS['observed'] = true;
        }
    }

    return ('ksort')($values, $flags);
}

$loader = require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $_SERVER['HTTP_X_CASE'];
$observed = false;
$error = null;
$warnings = 0;
$header = AcceptHeader::fromString('text/plain;B=2;a="x y"');
if ('negotiate' === $mode) {
    $request = Request::create('/test', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html;q=0.4,application/json;q=0.9']);
    $result = [$request->getPreferredFormat(), $request->getAcceptableContentTypes()];
} elseif ('specificity' === $mode) {
    $item = AcceptHeader::fromString('*/plain;q=0.8,text/*;a=1;q=0.9,text/plain;q=0.1')->get('text/plain;a=1;extra=2');
    $result = [$item->getValue(), $item->getQuality()];
} elseif ('tie' === $mode) {
    $item = AcceptHeader::fromString('text/plain;a=1;q=0.5,text/plain;b=1;q=0.5')->get('text/plain;a=1;b=1;extra=2');
    $result = [$item->getIndex(), $item->getAttributes()];
} elseif ('duplicate' === $mode) {
    $header = AcceptHeader::fromString('a;q=0.5,b;q=0.5,a;q=0.5');
    $result = [(string) $header, array_keys($header->all())];
} elseif ('canonical' === $mode) {
    $result = [$header->has('text/plain;a="x y";b=2'), array_keys($header->all())];
} elseif ('filter-invalid' === $mode) {
    $header = AcceptHeader::fromString('a,b');
    set_error_handler(static function () use (&$warnings): bool {
        ++$warnings;

        return true;
    });
    try {
        $result = array_keys($header->filter('[')->all());
    } finally {
        restore_error_handler();
    }
} elseif ('sort-failure' === $mode) {
    $item = new class('second') extends AcceptHeaderItem {
        public bool $fail = true;

        public function getQuality(): float
        {
            if ($this->fail) {
                throw new \RuntimeException('Compare failed.');
            }

            return 1.0;
        }
    };
    $header = new AcceptHeader([(new AcceptHeaderItem('first'))->setQuality(0.5), $item]);
    try {
        $header->all();
    } catch (\RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    $item->fail = false;
    $result = [$error, array_keys($header->all())];
} else {
    $header = AcceptHeader::fromString(null);
    $result = [$header->all(), $header->first()];
}
$response = new Response(json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES), 200, ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'application/json']);
if ($warnings) {
    $response->headers->set('X-Warnings', (string) $warnings);
}
if ($error) {
    $response->headers->set('X-Recovered', 'yes');
}
$response->send(false);
file_put_contents($_SERVER['SYMFONY_ACCEPT_HEADER_FILE'], json_encode(['pid' => getmypid(), 'native' => \extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'error' => $error, 'warnings' => $warnings], \JSON_THROW_ON_ERROR));
