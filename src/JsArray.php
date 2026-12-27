<?php

declare(strict_types=1);

namespace Devalue;

/**
 * An array with identity: Devalue::stringify() writes it once however many
 * places hold it, and it may contain itself.
 *
 * PHP arrays are values, so Devalue::parse() shares a repeated array through
 * PHP references. A root array that contains itself cannot be returned that
 * way, so parse() returns it as a JsArray. You can also make one to send a
 * shared array: Devalue::stringify([$tags, $tags]) with $tags = new JsArray([...]).
 *
 * @implements \ArrayAccess<int, mixed>
 * @implements \IteratorAggregate<int, mixed>
 */
final class JsArray implements \ArrayAccess, \IteratorAggregate, \Countable
{
    /** @var list<mixed> */
    private array $items;

    /** @param list<mixed> $items */
    public function __construct(array $items = [])
    {
        $this->items = array_values($items);
    }

    /** The elements as a PHP array (Js::Hole in empty slots). */
    public function toArray(): array
    {
        return $this->items;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function getIterator(): \Generator
    {
        foreach ($this->items as $i => $item) {
            yield $i => $item;
        }
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]) && $this->items[$offset] !== Js::Hole;
    }

    public function &offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset];
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
            return;
        }
        if (!is_int($offset) || $offset < 0) {
            throw new \InvalidArgumentException('invalid array index');
        }
        for ($i = count($this->items); $i < $offset; $i++) {
            $this->items[$i] = Js::Hole;
        }
        $this->items[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        if (array_key_exists($offset, $this->items)) {
            $this->items[$offset] = Js::Hole;
        }
    }
}
