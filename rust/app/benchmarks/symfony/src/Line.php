<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Shop;

use Symfony\Component\Validator\Constraints as Assert;

final class Line
{
    public function __construct(
        #[Assert\NotBlank, Assert\Length(max: 20)]
        public readonly string $sku,
        #[Assert\Positive]
        public readonly int $quantity,
    ) {
    }
}
