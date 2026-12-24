<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
$factoryNative = false;
if ('1' === ($_SERVER['HTTP_X_SEED_FALLBACK'] ?? '0')) {
    $_POST = ['fallback' => 'post'];
    $_FILES = ['seed' => ['error' => \UPLOAD_ERR_NO_FILE, 'name' => '', 'type' => '', 'tmp_name' => '', 'size' => 0]];
}
Request::setFactory(static function (...$arguments) use (&$factoryNative) {
    $factoryNative = in_array('symfony_rust_request_globals', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

    return new class(...$arguments) extends Request {
        public bool $contentNative = false;
        public bool $payloadNative = false;
        protected $content {
            get {
                $this->contentNative = in_array('symfony_rust_request_content', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

                return $this->content;
            }
        }

        public function getContent(bool $asResource = false)
        {
            $this->payloadNative = $this->payloadNative || in_array('symfony_rust_request_payload', array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

            return parent::getContent($asResource);
        }
    };
});
$request = Request::createFromGlobals();
Request::setFactory(null);
if ('1' === ($_SERVER['HTTP_X_RESOURCE_FIRST'] ?? '0')) {
    $resource = $request->getContent(true);
    $body = stream_get_contents($resource);
    fclose($resource);
} else {
    $body = $request->getContent();
}
$resource = $request->getContent(true);
try {
    if ($body !== stream_get_contents($resource) || $body !== $request->getContent() || $body !== $request->getContent()) {
        throw new LogicException('Repeated body reads differ.');
    }
} finally {
    fclose($resource);
}
$files = [];
foreach ($request->files->all() as $key => $file) {
    $files[$key] = null === $file ? null : [$file->getClientOriginalName(), $file->getSize(), base64_encode(file_get_contents($file->getPathname())), $file->isValid()];
}
try {
    $payload = ['data' => $request->getPayload()->all()];
} catch (Throwable $error) {
    $payload = ['error' => [$error::class, $error->getMessage(), $error->getCode(), $error->getPrevious()?->getCode()]];
}
echo json_encode([
    'pid' => getmypid(),
    'native' => extension_loaded('symfony_rust'),
    'factory_native' => $factoryNative,
    'content_native' => $request->contentNative,
    'payload_native' => $request->payloadNative,
    'authoritative' => $loader->isClassMapAuthoritative(),
    'query' => $request->query->all(),
    'form' => $request->request->all(),
    'cookies' => $request->cookies->all(),
    'files' => $files,
    'body' => base64_encode($body),
    'payload' => $payload,
], \JSON_THROW_ON_ERROR);
