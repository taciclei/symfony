<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Static analysis declarations only. The extension provides these functions at runtime.

function symfony_rust_call_listeners(mixed &$listeners, array $arguments, bool $stoppable): void
{
}

function symfony_rust_add_listener(mixed &$listeners, mixed $event_name, mixed $listener, int $priority): void
{
}
