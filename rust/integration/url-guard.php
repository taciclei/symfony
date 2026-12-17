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

$loader = require \dirname(__DIR__, 2).'/vendor/autoload.php';

function installUrlGuards(): void
{
    function str_contains(&$path, $needle)
    {
        $GLOBALS['checks'][] = 'contains';

        return ('str_contains')($path, $needle);
    }

    function str_starts_with(&$path, $prefix)
    {
        $GLOBALS['checks'][] = 'starts';

        return ('str_starts_with')($path, $prefix);
    }

    function preg_match($pattern, &$path)
    {
        $GLOBALS['checks'][] = 'scheme';
        $path = 'modified';

        return true;
    }
}

if (\extension_loaded('symfony_rust')) {
    foreach (['route' => 2, 'suffix' => 3, 'directory' => 3] as $operation => $count) {
        $parameters = (new \ReflectionFunction('symfony_rust_url_'.$operation))->getParameters();
        for ($i = 0; $i < $count; ++$i) {
            if (!$parameters[$i]->getAttributes(\SensitiveParameter::class)) {
                throw new \LogicException('Unprotected URL argument.');
            }
        }
    }
}

$mode = $_SERVER['HTTP_X_CASE'] ?? $argv[1];
$GLOBALS['checks'] = [];
$stack = new class extends RequestStack {
    public int $calls = 0;

    public function getMainRequest(): ?Request
    {
        ++$this->calls;

        return null;
    }
};
$helper = new UrlHelper($stack);
match ($mode) {
    'contains' => $helper->getAbsoluteUrl('a://b'),
    'starts' => $helper->getAbsoluteUrl('//cdn'),
    'scheme' => $helper->getAbsoluteUrl('tel:1'),
    'relative' => $helper->getRelativePath('//cdn'),
    default => null,
};
if ('recovery' !== $mode) {
    installUrlGuards();
}

$results = [];
for ($i = 0; $i < 2; ++$i) {
    $results[] = $helper->getAbsoluteUrl('/file');
    $results[] = $helper->getRelativePath('/file');
}
header('Content-Type: application/json');
echo json_encode([
    'pid' => getmypid(),
    'native' => \extension_loaded('symfony_rust'),
    'authoritative' => $loader->isClassMapAuthoritative(),
    'checks' => $GLOBALS['checks'],
    'calls' => $stack->calls,
    'results' => $results,
], \JSON_THROW_ON_ERROR);
