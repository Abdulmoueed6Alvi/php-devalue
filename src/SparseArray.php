<?php

declare(strict_types=1);

namespace Devalue;

/**
 * A JavaScript array with a length and only some slots filled, such as
 * `a = []; a[1000000] = "far"`. devalue sends very sparse arrays this way;
 * the declared length never allocates memory.
 *
 * @implements \IteratorAggregate<int, mixed>
 * @implements \ArrayAccess<int, mixed>
 */
final class SparseArray implements \IteratorAggregate, \ArrayAccess, \Countable
{
    /** @var array<int, mixed> filled index => value */
    private array $items;

    /** @param array<int, mixed> $items */
    public function __construct(public int $length, array $items = [])
    {
        if ($length < 0 || $length > 4294967295) {
            throw new \InvalidArgumentException("invalid array length $length");
        }
        $this->items = [];
        foreach ($items as $i => $value) {
            $this->offsetSet($i, $value);
        }
    }

    /** @return array<int, mixed> the filled slots, index => value, in index order */
    public function items(): array
    {
        $items = $this->items;
        ksort($items);
        return $items;
    }

    /** The whole array, with Js::Hole in the empty slots. Mind the memory for long arrays. */
    public function toArray(): array
    {
        $out = array_fill(0, $this->length, Js::Hole);
        foreach ($this->items as $i => $value) {
            $out[$i] = $value;
        }
        return $out;
    }

    public function getIterator(): \Generator
    {
        yield from $this->items();
    }

    /** The number of filled slots (use $length for the array's length). */
    public function count(): int
    {
        return count($this->items);
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->items);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return array_key_exists($offset, $this->items) ? $this->items[$offset] : Js::Hole;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (!is_int($offset) || $offset < 0 || $offset > 4294967294) {
            throw new \InvalidArgumentException('invalid array index');
        }
        $this->items[$offset] = $value;
        if ($offset >= $this->length) {
            $this->length = $offset + 1;
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->items[$offset]);
    }
}
