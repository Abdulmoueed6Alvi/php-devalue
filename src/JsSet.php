<?php

declare(strict_types=1);

namespace Devalue;

use Devalue\Internal\Key;

/**
 * An ordered set with JavaScript Set semantics (values match as JsMap keys do).
 *
 * @implements \IteratorAggregate<int, mixed>
 */
final class JsSet implements \IteratorAggregate, \Countable
{
    /** @var list<mixed> */
    private array $items = [];
    /** @var array<string, int> */
    private array $index = [];
    /** @var list<object> */
    private array $objects = [];

    /** @param iterable<mixed> $items */
    public function __construct(iterable $items = [])
    {
        foreach ($items as $item) {
            $this->add($item);
        }
    }

    public function add(mixed $value): static
    {
        $value = Key::normalize($value);
        $k = Key::of($value);
        if (!isset($this->index[$k])) {
            if (is_object($value)) {
                $this->objects[] = $value;
            }
            $this->index[$k] = count($this->items);
            $this->items[] = $value;
        }
        return $this;
    }

    public function has(mixed $value): bool
    {
        return isset($this->index[Key::of($value)]);
    }

    public function delete(mixed $value): bool
    {
        $k = Key::of($value);
        if (!isset($this->index[$k])) {
            return false;
        }
        $i = $this->index[$k];
        array_splice($this->items, $i, 1);
        unset($this->index[$k]);
        foreach ($this->index as $name => $pos) {
            if ($pos > $i) {
                $this->index[$name] = $pos - 1;
            }
        }
        return true;
    }

    public function clear(): void
    {
        $this->items = $this->index = $this->objects = [];
    }

    public function count(): int
    {
        return count($this->items);
    }

    /** @return list<mixed> */
    public function toArray(): array
    {
        return $this->items;
    }

    public function getIterator(): \Generator
    {
        yield from $this->items;
    }
}
