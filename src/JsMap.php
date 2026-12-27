<?php

declare(strict_types=1);

namespace Devalue;

use Devalue\Internal\Key;

/**
 * An ordered map with JavaScript Map semantics: keys may be any value.
 * Strings, numbers, booleans, null, Js::Undefined and bigints match by
 * value (NaN matches NaN, -0 matches 0); objects match by identity; an
 * array key never matches another, as in JavaScript.
 *
 *     foreach ($map as $key => $value) { ... }   // keys keep their types
 *
 * @implements \IteratorAggregate<mixed, mixed>
 */
final class JsMap implements \IteratorAggregate, \Countable
{
    /** @var list<mixed> */
    private array $keys = [];
    /** @var list<mixed> */
    private array $values = [];
    /** @var array<string, int> */
    private array $index = [];
    /** @var list<object> objects used as keys, kept alive so their ids stay unique */
    private array $objects = [];

    /** @param iterable<array{mixed, mixed}> $entries [key, value] pairs */
    public function __construct(iterable $entries = [])
    {
        foreach ($entries as [$key, $value]) {
            $this->set($key, $value);
        }
    }

    /** A map from a PHP array's keys and values. */
    public static function fromArray(array $array): self
    {
        $map = new self();
        foreach ($array as $key => $value) {
            $map->set($key, $value);
        }
        return $map;
    }

    public function set(mixed $key, mixed $value): static
    {
        $key = Key::normalize($key);
        $k = Key::of($key);
        if (isset($this->index[$k])) {
            $this->values[$this->index[$k]] = $value;
            return $this;
        }
        if (is_object($key)) {
            $this->objects[] = $key;
        }
        $this->index[$k] = count($this->keys);
        $this->keys[] = $key;
        $this->values[] = $value;
        return $this;
    }

    public function get(mixed $key, mixed $default = null): mixed
    {
        $i = $this->index[Key::of($key)] ?? null;
        return $i === null ? $default : $this->values[$i];
    }

    public function has(mixed $key): bool
    {
        return isset($this->index[Key::of($key)]);
    }

    public function delete(mixed $key): bool
    {
        $k = Key::of($key);
        if (!isset($this->index[$k])) {
            return false;
        }
        $i = $this->index[$k];
        array_splice($this->keys, $i, 1);
        array_splice($this->values, $i, 1);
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
        $this->keys = $this->values = $this->index = $this->objects = [];
    }

    public function count(): int
    {
        return count($this->keys);
    }

    /** @return list<mixed> */
    public function keys(): array
    {
        return $this->keys;
    }

    /** @return list<mixed> */
    public function values(): array
    {
        return $this->values;
    }

    /** @return list<array{mixed, mixed}> */
    public function entries(): array
    {
        $out = [];
        foreach ($this->keys as $i => $key) {
            $out[] = [$key, $this->values[$i]];
        }
        return $out;
    }

    /**
     * A PHP array, for maps whose keys are strings or integers.
     *
     * @throws \LogicException when a key cannot be a PHP array key
     */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->keys as $i => $key) {
            if (!is_string($key) && !is_int($key)) {
                throw new \LogicException(get_debug_type($key) . ' cannot be a PHP array key');
            }
            $out[$key] = $this->values[$i];
        }
        return $out;
    }

    public function getIterator(): \Generator
    {
        foreach ($this->keys as $i => $key) {
            yield $key => $this->values[$i];
        }
    }
}
