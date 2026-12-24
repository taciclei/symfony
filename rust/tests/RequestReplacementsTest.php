<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestReplacementsTest extends TestCase
{
    #[DataProvider('replacementMasks')]
    public function testOnlySelectedBagsAreReplaced(int $mask)
    {
        $source = new Request(['q' => 1], ['p' => 2], ['id' => 3], ['cart' => 4], [], ['HTTP_X_PAGE' => 'old'], 'body');
        $source->headers->set('x-local', 'keep');
        $file = ['name' => '', 'type' => '', 'tmp_name' => '', 'size' => 0, 'error' => \UPLOAD_ERR_NO_FILE];
        $arguments = [['new' => 1], [], ['route' => 'show'], ['session' => 'two'], ['missing' => $file], ['HTTP_X_PAGE' => 'new']];
        foreach ($arguments as $i => $values) {
            if (!($mask & (1 << $i))) {
                $arguments[$i] = null;
            }
        }

        $copy = $source->duplicate(...$arguments);
        foreach (['query', 'request', 'attributes', 'cookies', 'files', 'server'] as $i => $name) {
            self::assertNotSame($source->{$name}, $copy->{$name});
            $expected = $arguments[$i] ?? $source->{$name}->all();
            self::assertSame('files' === $name && $expected ? ['missing' => null] : $expected, $copy->{$name}->all());
        }
        self::assertNotSame($source->headers, $copy->headers);
        self::assertSame(null === $arguments[5] ? 'old' : 'new', $copy->headers->get('x-page'));
        self::assertSame(null === $arguments[5] ? 'keep' : null, $copy->headers->get('x-local'));
        self::assertSame('old', $source->headers->get('x-page'));
        self::assertSame('body', $copy->getContent());
    }

    public static function replacementMasks(): iterable
    {
        for ($mask = 0; $mask < 64; ++$mask) {
            yield [$mask];
        }
    }

    #[DataProvider('routeFormats')]
    public function testRoutePresenceAndCachedFormatAreIndependent(array $source, array $replacement, array $attributes, ?string $format)
    {
        $request = new Request(attributes: $source);
        $request->setRequestFormat('cached');
        $copy = $request->duplicate(attributes: $replacement);

        self::assertSame($attributes, $copy->attributes->all());
        self::assertSame($format, $copy->getRequestFormat(null));
        self::assertSame('cached', $request->getRequestFormat(null));
    }

    public static function routeFormats(): iterable
    {
        yield [[], [], [], 'cached'];
        yield [['_format' => null], [], ['_format' => null], 'cached'];
        yield [['_format' => 'xml'], ['x' => 1], ['x' => 1, '_format' => 'xml'], 'xml'];
        foreach ([null, '', '0', 'json'] as $format) {
            yield [['_format' => 'xml'], ['_format' => $format], ['_format' => $format], $format ?: 'cached'];
        }
    }

    public function testFailedFileReplacementDoesNotChangeSourceOrReplayEarlierWrites()
    {
        $source = new Request(['before' => 1], server: ['HTTP_X_PAGE' => 'original']);
        try {
            $source->duplicate(query: ['q' => 'changed'], files: ['broken' => 42], server: ['HTTP_X_PAGE' => 'new']);
            self::fail('FileBag must reject a scalar.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('An uploaded file must be an array or an instance of UploadedFile.', $e->getMessage());
        }

        self::assertSame(['before' => 1], $source->query->all());
        self::assertSame('original', $source->headers->get('x-page'));
        self::assertSame('new', $source->duplicate(server: ['HTTP_X_PAGE' => 'new'])->headers->get('x-page'));
    }

    public function testReplacementsKeepReferencesAndSeparateFutureChanges()
    {
        $value = 'initial';
        $source = new Request();
        $copy = $source->duplicate(query: ['q' => &$value], attributes: ['_format' => &$value]);
        $value = 'new';
        $copy->query->set('external', 'local');

        self::assertSame('new', $copy->query->get('q'));
        self::assertSame('new', $copy->attributes->get('_format'));
        self::assertSame('initial', $copy->getRequestFormat(null));
        self::assertSame([], $source->query->all());
    }
}
