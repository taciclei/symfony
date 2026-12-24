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

use function symfony_rust_http_stream_json_prepare as prepareJsonArray;

/**
 * StreamedJsonResponse represents a streamed HTTP response for JSON.
 *
 * A StreamedJsonResponse uses a structure and generics to create an
 * efficient resource-saving JSON response.
 *
 * It is recommended to use flush() function after a specific number of items to directly stream the data.
 *
 * @see flush()
 *
 * @author Alexander Schranz <alexander@sulu.io>
 *
 * Example usage:
 *
 *     function loadArticles(): \Generator
 *         // some streamed loading
 *         yield ['title' => 'Article 1'];
 *         yield ['title' => 'Article 2'];
 *         yield ['title' => 'Article 3'];
 *         // recommended to use flush() after every specific number of items
 *     }),
 *
 *     $response = new StreamedJsonResponse(
 *         // json structure with generators in which will be streamed
 *         [
 *             '_embedded' => [
 *                 'articles' => loadArticles(), // any generator which you want to stream as list of data
 *             ],
 *         ],
 *     );
 */
class StreamedJsonResponse extends StreamedResponse
{
    private const PLACEHOLDER = '__symfony_json__';

    /**
     * @param mixed[]                        $data            JSON Data containing PHP generators which will be streamed as list of data or a Generator
     * @param int                            $status          The HTTP status code (200 "OK" by default)
     * @param array<string, string|string[]> $headers         An array of HTTP headers
     * @param int                            $encodingOptions Flags for the json_encode() function
     */
    public function __construct(
        private readonly iterable $data,
        int $status = 200,
        array $headers = [],
        private int $encodingOptions = JsonResponse::DEFAULT_ENCODING_OPTIONS,
    ) {
        parent::__construct($this->stream(...), $status, $headers);

        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_http_stream_json_type(fn () => $this->headers);

            return;
        }

        if (!$this->headers->get('Content-Type')) {
            $this->headers->set('Content-Type', 'application/json');
        }
    }

    private function stream(): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_http_stream_json_start($this->encodingOptions, \JSON_THROW_ON_ERROR, \JSON_NUMERIC_CHECK, function (int $options, int $keyOptions): void {
                $this->streamData($this->data, $options, $keyOptions);
            });

            return;
        }

        $jsonEncodingOptions = \JSON_THROW_ON_ERROR | $this->encodingOptions;
        $keyEncodingOptions = $jsonEncodingOptions & ~\JSON_NUMERIC_CHECK;

        $this->streamData($this->data, $jsonEncodingOptions, $keyEncodingOptions);
    }

    private function streamData(mixed $data, int $jsonEncodingOptions, int $keyEncodingOptions): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_http_stream_json_data($data, [
                'placeholder' => self::PLACEHOLDER,
                'array' => function () use ($data, $jsonEncodingOptions, $keyEncodingOptions): void { $this->streamArray($data, $jsonEncodingOptions, $keyEncodingOptions); },
                'iterable' => static fn () => is_iterable($data),
                'iterate' => function () use ($data, $jsonEncodingOptions, $keyEncodingOptions): void { $this->streamIterable($data, $jsonEncodingOptions, $keyEncodingOptions); },
                'encode' => static function () use ($data, $jsonEncodingOptions): void { echo json_encode($data, $jsonEncodingOptions); },
            ]);

            return;
        }

        if (\is_array($data)) {
            $this->streamArray($data, $jsonEncodingOptions, $keyEncodingOptions);

            return;
        }

        if (is_iterable($data) && !$data instanceof \JsonSerializable) {
            $this->streamIterable($data, $jsonEncodingOptions, $keyEncodingOptions);

            return;
        }

        echo json_encode($data, $jsonEncodingOptions);
    }

    private function streamArray(array $data, int $jsonEncodingOptions, int $keyEncodingOptions): void
    {
        static $prepare = \defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_http_stream_json_prepare');

        if ($prepare && null !== $prepared = prepareJsonArray($data, self::PLACEHOLDER)) {
            [$data, $generators] = $prepared;
            unset($prepared);
        } else {
            $generators = [];

            array_walk_recursive($data, static function (&$item, $key) use (&$generators) {
                if (\defined('SYMFONY_RUST_ABI_1')) {
                    symfony_rust_http_stream_json_leaf($key, self::PLACEHOLDER, [&$item], [
                        'key' => static function () use (&$generators, $key): void { $generators[] = $key; },
                        'item' => static function () use (&$generators, &$item): void { $generators[] = $item; },
                    ]);

                    return;
                }

                if (self::PLACEHOLDER === $key) {
                    // if the placeholder is already in the structure it should be replaced with a new one that explode
                    // works like expected for the structure
                    $generators[] = $key;
                }

                // generators should be used but for better DX all kind of Traversable and objects are supported
                if (\is_object($item)) {
                    $generators[] = $item;
                    $item = self::PLACEHOLDER;
                } elseif (self::PLACEHOLDER === $item) {
                    // if the placeholder is already in the structure it should be replaced with a new one that explode
                    // works like expected for the structure
                    $generators[] = $item;
                }
            });
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            $generator = null;
            try {
                symfony_rust_http_stream_json_array(self::PLACEHOLDER, [&$generator], [
                    'encode' => static fn () => json_encode($data, $jsonEncodingOptions),
                    'generators' => static function () use (&$generators) { return $generators; },
                    'emit' => static function ($part): void { echo $part; },
                    'row' => static function () use (&$generator, $jsonEncodingOptions): void { echo json_encode($generator, $jsonEncodingOptions); },
                    'stream' => function () use (&$generator, $jsonEncodingOptions, $keyEncodingOptions): void { $this->streamData($generator, $jsonEncodingOptions, $keyEncodingOptions); },
                ]);
            } finally {
                $generators = [];
                $generator = null;
            }

            return;
        }

        $jsonParts = explode('"'.self::PLACEHOLDER.'"', json_encode($data, $jsonEncodingOptions));

        foreach ($generators as $index => $generator) {
            // send first and between parts of the structure
            echo $jsonParts[$index];

            $this->streamData($generator, $jsonEncodingOptions, $keyEncodingOptions);
        }

        // send last part of the structure
        echo $jsonParts[array_key_last($jsonParts)];
    }

    private function streamIterable(iterable $iterable, int $jsonEncodingOptions, int $keyEncodingOptions): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            /** @var mixed $item Assigned by the native iterator before each callback. */
            $item = $key = null;
            try {
                symfony_rust_http_stream_json_iterable($iterable, [&$item, &$key], [
                    'emit' => static function ($part): void { echo $part; },
                    'key' => static function () use (&$key, $keyEncodingOptions): void { echo json_encode((string) $key, $keyEncodingOptions).':'; },
                    'placeholder' => self::PLACEHOLDER,
                    'row' => static function () use (&$item, $jsonEncodingOptions): void { echo json_encode($item, $jsonEncodingOptions); },
                    'array' => function () use (&$item, $jsonEncodingOptions, $keyEncodingOptions): void { $this->streamArray($item, $jsonEncodingOptions, $keyEncodingOptions); },
                    'stream' => function () use (&$item, $jsonEncodingOptions, $keyEncodingOptions): void { $this->streamData($item, $jsonEncodingOptions, $keyEncodingOptions); },
                ]);
            } finally {
                $key = null;
                $item = null;
            }

            return;
        }

        $isFirstItem = true;
        $startTag = '[';

        foreach ($iterable as $key => $item) {
            if ($isFirstItem) {
                $isFirstItem = false;
                // depending on the first elements key the generator is detected as a list or map
                // we can not check for a whole list or map because that would hurt the performance
                // of the streamed response which is the main goal of this response class
                if (0 !== $key) {
                    $startTag = '{';
                }

                echo $startTag;
            } else {
                // if not first element of the generic, a separator is required between the elements
                echo ',';
            }

            if ('{' === $startTag) {
                echo json_encode((string) $key, $keyEncodingOptions).':';
            }

            $this->streamData($item, $jsonEncodingOptions, $keyEncodingOptions);
        }

        if ($isFirstItem) { // indicates that the generator was empty
            echo '[';
        }

        echo '[' === $startTag ? ']' : '}';
    }
}
