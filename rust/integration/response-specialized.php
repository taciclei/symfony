<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

final class SpecializedResponseRecorder
{
    public static array $frames = [];

    public static function record(): void
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
    }
}

class SpecializedJsonResponse extends JsonResponse
{
    protected ?string $callback = null {
        get {
            SpecializedResponseRecorder::record();

            return $this->callback;
        }
    }

    public function setData(mixed $data = []): static
    {
        SpecializedResponseRecorder::record();

        return parent::setData($data);
    }

    public function setJson(string $json): static
    {
        SpecializedResponseRecorder::record();

        return parent::setJson($json);
    }

    protected function update(): static
    {
        SpecializedResponseRecorder::record();

        return parent::update();
    }
}

class SpecializedRedirectResponse extends RedirectResponse
{
    public function initialize(string $url, int $status): void
    {
        parent::__construct($url, $status);
    }

    public function setTargetUrl(string $url): static
    {
        SpecializedResponseRecorder::record();

        return parent::setTargetUrl($url);
    }

    public function setContent(?string $content): static
    {
        SpecializedResponseRecorder::record();

        return parent::setContent($content);
    }
}

$mode = $_SERVER['HTTP_X_CASE'];
$error = null;
if (str_starts_with($mode, 'json')) {
    $response = 'json-raw' === $mode ? SpecializedJsonResponse::fromJsonString('{"raw":1}') : new SpecializedJsonResponse(['value' => '<tag>']);
    try {
        if ('jsonp' === $mode || 'json-callback-error' === $mode) {
            $response->setCallback('client.done');
        }
        if ('json-error' === $mode) {
            $response->setData(["bad\xff"]);
        } elseif ('json-callback-error' === $mode) {
            $response->setCallback('false');
        } elseif ('json-recovery' === $mode) {
            $response->setData(['recovered' => true]);
        }
    } catch (Throwable $caught) {
        $error = [$caught::class, $caught->getMessage()];
    }
} else {
    $response = new SpecializedRedirectResponse('/next?x=<tag>&q="v"', 'redirect-permanent' === $mode ? 308 : 301, 'redirect-permanent' === $mode ? ['CaChE-CoNtRoL' => 'public'] : []);
    try {
        if ('redirect-invalid' === $mode) {
            $response->initialize('/rejected', 404);
        } elseif ('redirect-empty' === $mode) {
            $response->initialize('', 302);
        }
    } catch (Throwable $caught) {
        $error = [$caught::class, $caught->getMessage()];
    }
}
$response->headers->set('Date', 'Wed, 21 Oct 2015 07:28:00 GMT');
$response->send(false);
$paths = [];
foreach (['json_initialize', 'json_callback', 'json_data', 'json_update', 'redirect_initialize', 'redirect_target'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_http_'.$operation, SpecializedResponseRecorder::$frames, true);
}
file_put_contents($_SERVER['SYMFONY_SPECIALIZED_FILE'], json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(),
    'paths' => $paths, 'error' => $error,
], \JSON_THROW_ON_ERROR));
