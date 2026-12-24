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
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class RequestDuplicateLifetimeTest extends TestCase
{
    #[DataProvider('failures')]
    public function testAnExceptionDoesNotRetainEitherRequest(array $arguments, string $exception, string $message)
    {
        $source = new class extends Request {
            public static WeakReference $duplicate;
            public InputBag $query {
                set {
                    if ($value->has('fail')) {
                        throw new LogicException('Query replacement failed.');
                    }
                    $this->query = $value;
                }
            }

            public function __clone()
            {
                parent::__clone();
                self::$duplicate = WeakReference::create($this);
            }

            public function getRequestFormat(?string $default = 'html'): ?string
            {
                throw new LogicException('Format lookup failed.');
            }
        };
        $original = WeakReference::create($source);
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $source->duplicate(...$arguments);
            self::fail('Expected request duplication to fail.');
        } catch (LogicException $error) {
            self::assertSame($exception, $error::class);
            self::assertSame($message, $error->getMessage());
            self::assertNull($source::$duplicate->get());
            unset($source);
            self::assertNull($original->get());
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }

    public static function failures(): iterable
    {
        yield 'query setter' => [['query' => ['fail' => true]], LogicException::class, 'Query replacement failed.'];
        yield 'file replacement' => [['files' => ['invalid' => false]], InvalidArgumentException::class, 'An uploaded file must be an array or an instance of UploadedFile.'];
        yield 'format lookup' => [[], LogicException::class, 'Format lookup failed.'];
    }
}
