<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Controller\ArgumentResolver;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function symfony_rust_argument_attribute as resolveAttribute;

/**
 * Yields a non-variadic argument's value from the request attributes.
 *
 * @author Iltar van der Berg <kjarli@gmail.com>
 */
final class RequestAttributeValueResolver implements ValueResolverInterface
{
    private const STANDARD_CONTAINS = 1;
    private const STANDARD_FILTER = 2;
    private const CUSTOM_FUNCTION = 4;

    private static int $builtins = 0;

    public function resolve(Request $request, ArgumentMetadata $argument): array
    {
        if ($argument->isVariadic()) {
            return [];
        }

        if (\extension_loaded('symfony_rust') && null !== $value = resolveAttribute($request, $argument, self::$builtins)) {
            return $value;
        }

        $name = $argument->getName();
        if (!$request->attributes->has($name)) {
            return [];
        }

        $value = $request->attributes->get($name);

        if (null === $value && $argument->isNullable()) {
            return [null];
        }

        $type = $argument->getType();

        // Skip when no type declaration or complex types; fall back to other resolvers/defaults
        if (null === $type || str_contains($type, '|') || str_contains($type, '&')) {
            return [$value];
        }

        // Let Zend bind both str_contains calls before using native type selection.
        if (!self::$builtins && \extension_loaded('symfony_rust')) {
            self::$builtins = !\function_exists(__NAMESPACE__.'\\str_contains') && (new \ReflectionFunction('str_contains'))->isInternal() ? self::STANDARD_CONTAINS : self::CUSTOM_FUNCTION;
        }

        if ('string' === $type) {
            if (!\is_scalar($value) && !$value instanceof \Stringable) {
                throw new NotFoundHttpException(\sprintf('The value for the "%s" route parameter is invalid.', $name));
            }

            $value = (string) $value;
        } elseif ('bool' === $type) {
            if (self::STANDARD_CONTAINS === self::$builtins) {
                self::$builtins |= !\function_exists(__NAMESPACE__.'\\filter_var') && \function_exists('filter_var') && (new \ReflectionFunction('filter_var'))->isInternal() ? self::STANDARD_FILTER : self::CUSTOM_FUNCTION;
            }

            if (null === $value = filter_var($value, \FILTER_VALIDATE_BOOL, ['flags' => \FILTER_NULL_ON_FAILURE | \FILTER_REQUIRE_SCALAR])) {
                throw new NotFoundHttpException(\sprintf('The value for the "%s" route parameter is invalid.', $name));
            }
        } elseif (null !== $cast = match ($type) {
            'int' => static fn (int $v): int => $v,
            'float' => static fn (float $v): float => $v,
            default => null,
        }) {
            // Coerce the value as PHP would when passing it to the typed controller
            // argument, so a zero-padded "06" still resolves to 6 while a value that
            // would raise a TypeError (overflow, "abc") becomes a 404.
            try {
                $value = $cast($value);
            } catch (\TypeError) {
                throw new NotFoundHttpException(\sprintf('The value for the "%s" route parameter is invalid.', $name));
            }
        } elseif (null !== $value && !\is_object($value) && (class_exists($type) || interface_exists($type))) {
            // A non-object can never satisfy a class-typed parameter; abstain so that the failure
            // is reported as an unresolvable argument instead of a TypeError in the controller.
            // Mismatching objects are passed through: a listener on kernel.controller_arguments
            // may still replace them, as ErrorListener does for FlattenException.
            throw new NearMissValueResolverException(\sprintf('The "%s" request attribute holds a "%s", which cannot be passed to a parameter typed "%s".', $name, get_debug_type($value), $type));
        }

        return [$value];
    }
}
