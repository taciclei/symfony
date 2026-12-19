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

use function symfony_rust_accept_bound as acceptBound;

// Help opcache.preload discover always-needed symbols
class_exists(AcceptHeaderItem::class);

/**
 * Represents an Accept-* header.
 *
 * An accept header is compound with a list of items,
 * sorted by descending quality.
 *
 * @author Jean-François Simon <contact@jfsimon.fr>
 */
class AcceptHeader
{
    /**
     * @var array<string, AcceptHeaderItem>
     */
    private array $items = [];

    private bool $sorted = true;

    /**
     * @param AcceptHeaderItem[] $items
     */
    public function __construct(array $items)
    {
        if (\extension_loaded('symfony_rust')) {
            /** @var AcceptHeaderItem|null $item */
            $item = null;
            try {
                symfony_rust_accept_header_init($items, [&$item], function () use (&$item) { return $this->add($item); });
            } finally {
                $item = null;
            }

            return;
        }

        foreach ($items as $item) {
            $this->add($item);
        }
    }

    /**
     * Builds an AcceptHeader instance from a string.
     */
    public static function fromString(?string $headerValue): self
    {
        if (\extension_loaded('symfony_rust')) {
            static $shift;
            $items = $parts = [];
            /** @var int|null $i */
            $i = null;
            /** @var array|null $part */
            $part = null;
            /** @var AcceptHeaderItem|null $item */
            $item = null;
            try {
                return symfony_rust_accept_header_parse([&$items, &$parts, &$i], [
                    'split' => static fn () => HeaderUtils::split($headerValue ?? '', ',;='),
                    'shift' => static function () use (&$parts, &$part, &$shift): void {
                        $shift ??= acceptBound('item') ? \array_shift(...) : array_shift(...);
                        $part = $shift($parts);
                    },
                    'create' => static function () use (&$parts, &$part, &$item): void { $item = new AcceptHeaderItem($part[0], HeaderUtils::combine($parts)); },
                    'index' => static function () use (&$item, &$i) { return $item->setIndex($i); },
                    'finish' => static function () use (&$items) { return new self($items); },
                ]);
            } finally {
                $items = [];
                $parts = [];
                $i = $part = $item = null;
            }
        }

        $items = [];
        foreach (HeaderUtils::split($headerValue ?? '', ',;=') as $i => $parts) {
            $part = array_shift($parts);
            $item = new AcceptHeaderItem($part[0], HeaderUtils::combine($parts));

            $items[] = $item->setIndex($i);
        }

        return new self($items);
    }

    /**
     * Returns header value's string representation.
     */
    public function __toString(): string
    {
        return implode(',', $this->items);
    }

    /**
     * Tests if header has given value.
     */
    public function has(string $value): bool
    {
        $canonicalKey = $this->getCanonicalKey(AcceptHeaderItem::fromString($value));

        return isset($this->items[$canonicalKey]);
    }

    /**
     * Returns given value's item, if exists.
     */
    public function get(string $value): ?AcceptHeaderItem
    {
        if (\extension_loaded('symfony_rust')) {
            $queryItem = $canonicalKey = null;
            $candidates = [];
            try {
                return symfony_rust_accept_header_get([
                    'query' => static function () use ($value, &$queryItem): void { $queryItem = AcceptHeaderItem::fromString($value.';q=1'); },
                    'canonical' => function () use (&$queryItem, &$canonicalKey): void { $canonicalKey = $this->getCanonicalKey($queryItem); },
                    'exact' => function () use (&$canonicalKey) { return $this->items[$canonicalKey] ?? null; },
                    'filter' => function () use (&$queryItem, &$candidates): void { $candidates = symfony_rust_accept_header_filter($this->items, fn (AcceptHeaderItem $item) => $this->matches($item, $queryItem)); },
                    'has_candidates' => static function () use (&$candidates): bool { return (bool) $candidates; },
                    'sort' => function () use (&$candidates, &$queryItem): void {
                        usort($candidates, fn ($a, $b) => symfony_rust_accept_header_compare([
                            fn () => $this->getSpecificity($b, $queryItem) <=> $this->getSpecificity($a, $queryItem),
                            static fn () => $b->getQuality() <=> $a->getQuality(),
                            static fn () => $a->getIndex() <=> $b->getIndex(),
                        ]));
                    },
                    'first' => static function () use (&$candidates) { return reset($candidates); },
                ]);
            } finally {
                $queryItem = null;
                $canonicalKey = null;
                $candidates = [];
            }
        }

        $queryItem = AcceptHeaderItem::fromString($value.';q=1');
        $canonicalKey = $this->getCanonicalKey($queryItem);

        if (isset($this->items[$canonicalKey])) {
            return $this->items[$canonicalKey];
        }

        // Collect and filter matching candidates
        if (!$candidates = array_filter($this->items, fn (AcceptHeaderItem $item) => $this->matches($item, $queryItem))) {
            return null;
        }

        usort(
            $candidates,
            fn ($a, $b) => $this->getSpecificity($b, $queryItem) <=> $this->getSpecificity($a, $queryItem) // Descending specificity
                ?: $b->getQuality() <=> $a->getQuality() // Descending quality
                ?: $a->getIndex() <=> $b->getIndex() // Ascending index (stability)
        );

        return reset($candidates);
    }

    /**
     * Adds an item.
     *
     * @return $this
     */
    public function add(AcceptHeaderItem $item): static
    {
        if (\extension_loaded('symfony_rust')) {
            symfony_rust_accept_header_add([
                'store' => fn () => $this->items[$this->getCanonicalKey($item)] = $item,
                'dirty' => fn () => $this->sorted = false,
            ]);

            return $this;
        }

        $this->items[$this->getCanonicalKey($item)] = $item;
        $this->sorted = false;

        return $this;
    }

    /**
     * Returns all items.
     *
     * @return AcceptHeaderItem[]
     */
    public function all(): array
    {
        $this->sort();

        return $this->items;
    }

    /**
     * Filters items on their value using given regex.
     */
    public function filter(string $pattern): self
    {
        if (\extension_loaded('symfony_rust')) {
            return new self(symfony_rust_accept_header_filter($this->items, static fn ($item) => preg_match($pattern, $item->getValue())));
        }

        return new self(array_filter($this->items, static fn ($item) => preg_match($pattern, $item->getValue())));
    }

    /**
     * Returns first item.
     */
    public function first(): ?AcceptHeaderItem
    {
        $this->sort();

        return $this->items ? reset($this->items) : null;
    }

    /**
     * Sorts items by descending quality.
     */
    private function sort(): void
    {
        if (\extension_loaded('symfony_rust')) {
            static $sort;
            symfony_rust_accept_header_sort([
                'sorted' => fn () => $this->sorted,
                'sort' => function () use (&$sort): void {
                    $sort ??= acceptBound('item') ? \uasort(...) : uasort(...);
                    $sort($this->items, static fn ($a, $b) => symfony_rust_accept_header_compare([
                        static fn () => $b->getQuality() <=> $a->getQuality(),
                        static fn () => $a->getIndex() <=> $b->getIndex(),
                    ]));
                },
                'done' => fn () => $this->sorted = true,
            ]);

            return;
        }

        if (!$this->sorted) {
            uasort($this->items, static fn ($a, $b) => $b->getQuality() <=> $a->getQuality() ?: $a->getIndex() <=> $b->getIndex());

            $this->sorted = true;
        }
    }

    /**
     * Generates the canonical key for storing/retrieving an item.
     */
    private function getCanonicalKey(AcceptHeaderItem $item): string
    {
        if (\extension_loaded('symfony_rust')) {
            // Bind each callable on first use, including when a previous
            // request field was simple enough for the native parser.
            static $sort, $match, $escape, $join;
            $attributes = [];
            $name = null;
            /** @var string|bool|null $value */
            $value = null;
            $quotedValue = null;
            try {
                return symfony_rust_accept_header_canonical([&$attributes, &$name, &$value, &$quotedValue], [
                    'params' => function () use ($item, &$attributes): void { $attributes = $this->getMediaParams($item); },
                    'sort' => static function () use (&$attributes, &$sort): void {
                        $sort ??= acceptBound('item') ? \ksort(...) : ksort(...);
                        $sort($attributes);
                    },
                    'match' => static function () use (&$value, &$match) {
                        $match ??= acceptBound('parameter') ? \preg_match(...) : preg_match(...);

                        return $match('/[\s;,=]/', $value);
                    },
                    'escape' => static function () use (&$value, &$escape) {
                        $escape ??= acceptBound('quoted') ? \addcslashes(...) : addcslashes(...);

                        return $escape($value, '"\\');
                    },
                    'join' => static function () use (&$join) {
                        $join ??= acceptBound('parameter') || !\function_exists(__NAMESPACE__.'\\implode');

                        return $join ? null : static fn (array $parts) => ';'.implode(';', $parts);
                    },
                    'part' => static function () use (&$name, &$quotedValue) { return $name.'='.$quotedValue; },
                    'value' => static fn () => $item->getValue(),
                ]);
            } finally {
                $attributes = [];
                $name = $value = $quotedValue = null;
            }
        }

        $parts = [];

        // Normalize and sort attributes for consistent key generation
        $attributes = $this->getMediaParams($item);
        ksort($attributes);

        foreach ($attributes as $name => $value) {
            if (null === $value) {
                $parts[] = $name; // Flag parameter (e.g., "flowed")
                continue;
            }

            // Quote values containing spaces, commas, semicolons, or equals per RFC 9110
            // This handles cases like 'format="value with space"' or similar.
            $quotedValue = \is_string($value) && preg_match('/[\s;,=]/', $value) ? '"'.addcslashes($value, '"\\').'"' : $value;

            $parts[] = $name.'='.$quotedValue;
        }

        return $item->getValue().($parts ? ';'.implode(';', $parts) : '');
    }

    /**
     * Checks if a given header item (range) matches a queried item (value).
     *
     * @param AcceptHeaderItem $rangeItem The item from the Accept header (e.g., text/*;format=flowed)
     * @param AcceptHeaderItem $queryItem The item being queried (e.g., text/plain;format=flowed;charset=utf-8)
     */
    private function matches(AcceptHeaderItem $rangeItem, AcceptHeaderItem $queryItem): bool
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_accept_header_matches([
                'range' => static fn () => strtolower($rangeItem->getValue()),
                'query' => static fn () => strtolower($queryItem->getValue()),
                'parameters' => fn () => $this->rangeParametersMatch($rangeItem, $queryItem),
            ]);
        }

        $rangeValue = strtolower($rangeItem->getValue());
        $queryValue = strtolower($queryItem->getValue());

        // Handle universal wildcard ranges
        if ('*' === $rangeValue || '*/*' === $rangeValue) {
            return $this->rangeParametersMatch($rangeItem, $queryItem);
        }

        // Queries for '*' only match wildcard ranges (handled above)
        if ('*' === $queryValue) {
            return false;
        }

        // Ensure media vs. non-media consistency
        $isQueryMedia = str_contains($queryValue, '/');
        $isRangeMedia = str_contains($rangeValue, '/');

        if ($isQueryMedia !== $isRangeMedia) {
            return false;
        }

        // Non-media: exact match only (wildcards handled above)
        if (!$isQueryMedia) {
            return $rangeValue === $queryValue && $this->rangeParametersMatch($rangeItem, $queryItem);
        }

        // Media type: type/subtype with wildcards
        [$queryType, $querySubtype] = explode('/', $queryValue, 2);
        [$rangeType, $rangeSubtype] = explode('/', $rangeValue, 2) + [1 => '*'];

        if ('*' !== $rangeType && $rangeType !== $queryType) {
            return false;
        }

        if ('*' !== $rangeSubtype && $rangeSubtype !== $querySubtype) {
            return false;
        }

        // Parameters must match
        return $this->rangeParametersMatch($rangeItem, $queryItem);
    }

    /**
     * Checks if the parameters of a range item are satisfied by the query item.
     *
     * Parameters are case-insensitive; range params must be a subset of query params.
     */
    private function rangeParametersMatch(AcceptHeaderItem $rangeItem, AcceptHeaderItem $queryItem): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $queryAttributes = $rangeAttributes = [];
            $name = null;
            /** @var string|bool|null $rangeValue */
            $rangeValue = null;
            /** @var string|bool|null $queryValue */
            $queryValue = null;
            try {
                return symfony_rust_accept_header_parameters([&$queryAttributes, &$rangeAttributes, &$name, &$rangeValue, &$queryValue], [
                    'query' => function () use ($queryItem, &$queryAttributes): void { $queryAttributes = $this->getMediaParams($queryItem); },
                    'range' => function () use ($rangeItem, &$rangeAttributes): void { $rangeAttributes = $this->getMediaParams($rangeItem); },
                    'query_lower' => static function () use (&$queryValue) { return strtolower($queryValue); },
                    'range_lower' => static function () use (&$rangeValue) { return strtolower($rangeValue); },
                ]);
            } finally {
                $queryAttributes = [];
                $rangeAttributes = [];
                $name = $rangeValue = $queryValue = null;
            }
        }

        $queryAttributes = $this->getMediaParams($queryItem);
        $rangeAttributes = $this->getMediaParams($rangeItem);

        foreach ($rangeAttributes as $name => $rangeValue) {
            if (!\array_key_exists($name, $queryAttributes)) {
                return false; // Missing required param
            }

            $queryValue = $queryAttributes[$name];

            if (null === $rangeValue) {
                return null === $queryValue; // Both flags or neither
            }

            if (null === $queryValue || strtolower($queryValue) !== strtolower($rangeValue)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Calculates a specificity score for sorting: media precision + param count.
     */
    private function getSpecificity(AcceptHeaderItem $item, AcceptHeaderItem $queryItem): int
    {
        if (\extension_loaded('symfony_rust')) {
            return symfony_rust_accept_header_specificity([
                'range' => static fn () => strtolower($item->getValue()),
                'query' => static fn () => strtolower($queryItem->getValue()),
                'count' => fn () => \count($this->getMediaParams($item)),
            ]);
        }

        $rangeValue = strtolower($item->getValue());
        $queryValue = strtolower($queryItem->getValue());

        $paramCount = \count($this->getMediaParams($item));

        $isQueryMedia = str_contains($queryValue, '/');
        $isRangeMedia = str_contains($rangeValue, '/');

        if (!$isQueryMedia && !$isRangeMedia) {
            return ('*' !== $rangeValue ? 2000 : 1000) + $paramCount;
        }

        [$rangeType, $rangeSubtype] = explode('/', $rangeValue, 2) + [1 => '*'];

        $specificity = match (true) {
            '*' !== $rangeSubtype => 3000, // Exact subtype (text/plain)
            '*' !== $rangeType => 2000,    // Type wildcard (text/*)
            default => 1000,               // Full wildcard (*/* or *)
        };

        return $specificity + $paramCount;
    }

    /**
     * Returns normalized attributes: keys lowercased, excluding 'q'.
     */
    private function getMediaParams(AcceptHeaderItem $item): array
    {
        if (\extension_loaded('symfony_rust')) {
            static $normalize = acceptBound('item') ? \array_change_key_case(...) : array_change_key_case(...);
            $attributes = [];
            try {
                return symfony_rust_accept_header_params([&$attributes], static function () use ($item, &$attributes, $normalize): void { $attributes = $normalize($item->getAttributes(), \CASE_LOWER); });
            } finally {
                $attributes = [];
            }
        }

        $attributes = array_change_key_case($item->getAttributes(), \CASE_LOWER);
        unset($attributes['q']);

        return $attributes;
    }
}
