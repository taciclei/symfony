<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\ExpressionRequestMatcher;

final class MatcherContextTest extends TestCase
{
    private static function matcher(Closure $evaluate): ExpressionRequestMatcher
    {
        return new ExpressionRequestMatcher(new class($evaluate) extends ExpressionLanguage {
            public function __construct(private Closure $callback)
            {
            }

            public function evaluate(Expression|string $expression, array $values = []): mixed
            {
                return ($this->callback)($values);
            }
        }, 'true');
    }

    public function testEachEvaluationReadsCurrentGettersAndOwnsItsValues()
    {
        $request = new class extends Request {
            public array $order = [];
            public int $round = 0;

            public function getMethod(): string
            {
                $this->order[] = 'method';

                return ++$this->round % 2 ? 'GET' : 'POST';
            }

            public function getPathInfo(): string
            {
                $this->order[] = 'path';

                return '/%252F+%00%FF/'.$this->round;
            }

            public function getHost(): string
            {
                $this->order[] = 'host';

                return 'host'.$this->round;
            }

            public function getClientIp(): ?string
            {
                $this->order[] = 'ip';
                $this->attributes = new ParameterBag(['round' => $this->round]);

                return 1 === $this->round ? null : '::1';
            }
        };
        $contexts = [];
        $matcher = self::matcher(static function (array $values) use (&$contexts) {
            $contexts[] = $values;
            $values['attributes']['round'] = 0;

            return true;
        });

        foreach ([1, 2, 3] as $round) {
            $request->order = [];
            self::assertTrue($matcher->matches($request));
            self::assertSame(['method', 'path', 'host', 'ip'], $request->order);
        }
        foreach ($contexts as $index => $context) {
            $round = $index + 1;
            self::assertSame([
                'request' => $request,
                'method' => $round % 2 ? 'GET' : 'POST',
                'path' => "/%2F+\0\xff/".$round,
                'host' => 'host'.$round,
                'ip' => 1 === $round ? null : '::1',
                'attributes' => ['round' => $round],
            ], $context);
        }
    }

    public function testSuspendedGetterLeavesTheOtherEvaluationIndependent()
    {
        $request = new class extends Request {
            public bool $pause = false;

            public function getPathInfo(): string
            {
                if ($this->pause) {
                    Fiber::suspend();
                }

                return '/%2B'.$this->attributes->get('id');
            }
        };
        $seen = [];
        $matcher = self::matcher(static function (array $values) use (&$seen) {
            $seen[] = [$values['path'], $values['attributes']['id']];

            return true;
        });

        $request->attributes->set('id', 1);
        self::assertTrue($matcher->matches($request));
        $other = clone $request;
        $request->pause = true;
        $request->attributes->set('id', 2);
        $fiber = new Fiber($matcher->matches(...));
        $fiber->start($request);
        self::assertTrue($fiber->isSuspended());
        $other->attributes->set('id', 3);
        self::assertTrue($matcher->matches($other));
        $fiber->resume();
        self::assertTrue($fiber->getReturn());
        self::assertSame([['/+1', 1], ['/+3', 3], ['/+2', 2]], $seen);
    }

    public function testReaderSelectionDoesNotKeepRequestCyclesAlive()
    {
        $matcher = self::matcher(static fn (array $values) => $values['request'] === $values['attributes']['self']);
        for ($i = 0; $i < 3; ++$i) {
            $request = Request::create('/test');
            $request->attributes->set('self', $request);
            $weak = WeakReference::create($request);
            self::assertTrue($matcher->matches($request));
            unset($request);
            gc_collect_cycles();
            self::assertNull($weak->get());
        }
    }
}
