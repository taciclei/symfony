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

final class Filter
{
    public function __construct(
        #[Assert\Positive]
        public readonly int $page = 1,
        #[Assert\Range(min: 1, max: 100)]
        public readonly int $limit = 30,
        #[Assert\Choice(choices: ['name', 'price'])]
        public readonly string $sort = 'name',
    ) {
    }
}
