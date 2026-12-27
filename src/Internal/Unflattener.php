<?php

declare(strict_types=1);

namespace Devalue\Internal;

use Devalue\ArrayBuffer;
use Devalue\BigInt;
use Devalue\Boxed;
use Devalue\Js;
use Devalue\JsArray;
use Devalue\JsMap;
use Devalue\JsRegExp;
use Devalue\JsSet;
use Devalue\NullObject;
use Devalue\ParseException;
use Devalue\SparseArray;
use Devalue\Temporal;
use Devalue\TypedArray;
use Devalue\Url;
use Devalue\UrlSearchParams;

/**
 * @internal
 *
 * A port of devalue's unflatten. Objects become \stdClass (or arrays with
 * $assoc), arrays become PHP arrays. An array that sits in more than one
 * place (or inside itself) is shared through PHP references, so it stays one
 * array, as in JavaScript.
 */
final class Unflattener
{
    private const SENTINELS = [-1, -3, -4, -5, -6];
    private const MAX_ARRAY_LEN = 4294967295;

    /** @var list<mixed> */
    private array $values;
    /** @var array<int, mixed> */
    private array $hydrated = [];
    /** @var array<int, true> */
    private array $done = [];
    /** @var array<int, array> storage for shared arrays; places that use them hold references */
    private array $slots = [];
    /** @var array<int, true> */
    private array $shared = [];
    /** @var array<int, true> arrays being built in assoc mode */
    private array $building = [];
    /** @var array<int, true>|null */
    private ?array $hydrating = null;

    /** @param array<string, callable> $revivers */
    private function __construct(array $values, private readonly array $revivers, private readonly bool $assoc)
    {
        $this->values = $values;
    }

    /** @param array<string, callable> $revivers */
    public static function run(mixed $parsed, array $revivers, bool $assoc): mixed
    {
        if (is_int($parsed) || is_float($parsed)) {
            $sentinel = self::sentinel($parsed);
            if ($sentinel !== null) {
                return $sentinel[0];
            }
            throw self::invalid();
        }
        if (!is_array($parsed) || $parsed === [] || !array_is_list($parsed)) {
            throw self::invalid();
        }
        $self = new self($parsed, $revivers, $assoc);
        if (!$assoc) {
            $self->findShared();
        }
        $root = $self->hydrate(0);
        if (isset($self->shared[0])) {
            // The root array contains itself. A PHP function cannot return such
            // an array by value (the inner references would lose their target),
            // so hand it over in a JsArray that shares the storage.
            $wrapper = new JsArray();
            $slot = &$self->slots[0];
            \Closure::bind(function () use (&$slot): void {
                $this->items = &$slot;
            }, $wrapper, JsArray::class)();
            return $wrapper;
        }
        return $root;
    }

    private static function invalid(): ParseException
    {
        return new ParseException('Invalid input');
    }

    /** @return array{mixed}|null */
    private static function sentinel(int|float $n): ?array
    {
        return match (true) {
            $n == -1 => [Js::Undefined],
            $n == -3 => [NAN],
            $n == -4 => [INF],
            $n == -5 => [-INF],
            $n == -6 => [-0.0],
            default => null,
        };
    }

    /** A whole, non-negative number as an int; null for anything else. */
    private static function idx(mixed $n): ?int
    {
        if (is_int($n)) {
            return $n >= 0 ? $n : null;
        }
        if (is_float($n) && is_finite($n) && floor($n) === $n && $n >= 0 && $n <= PHP_INT_MAX) {
            return (int) $n;
        }
        return null;
    }

    private static function isObjectEntry(mixed $raw): bool
    {
        return $raw instanceof \stdClass || (is_array($raw) && !array_is_list($raw));
    }

    private static function isPlainArray(mixed $raw): bool
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return false;
        }
        $first = $raw[0] ?? null;
        return !is_string($first) && !((is_int($first) || is_float($first)) && $first == -7);
    }

    /** @return array<int|string, mixed> */
    private static function props(mixed $raw): array
    {
        return $raw instanceof \stdClass ? (array) $raw : $raw;
    }

    /** Marks the plain arrays that more than one place refers to (or the root and something else). */
    private function findShared(): void
    {
        $count = [0 => 1];
        $seen = static function (mixed $n) use (&$count): void {
            $i = self::idx($n);
            if ($i !== null) {
                $count[$i] = ($count[$i] ?? 0) + 1;
            }
        };
        foreach ($this->values as $raw) {
            if (self::isObjectEntry($raw)) {
                foreach (self::props($raw) as $n) {
                    $seen($n);
                }
            } elseif (is_array($raw) && $raw !== []) {
                $first = $raw[0];
                if (is_string($first)) {
                    $n = count($raw);
                    if (isset($this->revivers[$first])) {
                        $seen($raw[1] ?? null);
                    } elseif ($first === 'Set' || $first === 'Map') {
                        for ($j = 1; $j < $n; $j++) {
                            $seen($raw[$j]);
                        }
                    } elseif ($first === 'null') {
                        for ($j = 2; $j < $n; $j += 2) {
                            $seen($raw[$j]);
                        }
                    } elseif ($first === 'Object') {
                        $seen($raw[1] ?? null);
                    }
                } elseif ((is_int($first) || is_float($first)) && $first == -7) {
                    $n = count($raw);
                    for ($j = 3; $j < $n; $j += 2) {
                        $seen($raw[$j]);
                    }
                } else {
                    foreach ($raw as $n) {
                        if (!((is_int($n) || is_float($n)) && $n == -2)) {
                            $seen($n);
                        }
                    }
                }
            }
        }
        foreach ($count as $i => $c) {
            if ($c > 1 && isset($this->values[$i]) && self::isPlainArray($this->values[$i])) {
                $this->shared[$i] = true;
            }
        }
    }

    private function sharedIndex(mixed $n): ?int
    {
        $i = self::idx($n);
        return ($i !== null && isset($this->shared[$i])) ? $i : null;
    }

    /**
     * The value at index $n, as a reference to the shared storage when the
     * value is a shared array ($isRef tells which).
     */
    private function &child(mixed $n, ?bool &$isRef): mixed
    {
        $j = $this->sharedIndex($n);
        if ($j !== null) {
            $this->buildSlot($j);
            $isRef = true;
            return $this->slots[$j];
        }
        $isRef = false;
        $value = $this->hydrate($n);
        return $value;
    }

    public function hydrate(mixed $index, bool $standalone = false): mixed
    {
        if (is_int($index) || is_float($index)) {
            $sentinel = self::sentinel($index);
            if ($sentinel !== null) {
                return $sentinel[0];
            }
        }
        if ($standalone || !(is_int($index) || is_float($index))) {
            throw self::invalid();
        }
        $i = self::idx($index);
        if ($i !== null && isset($this->done[$i])) {
            return isset($this->shared[$i]) ? $this->slots[$i] : $this->hydrated[$i];
        }
        if ($index >= count($this->values)) {
            throw self::invalid();
        }
        if ($i === null) {
            return Js::Undefined; // a negative or fractional index reads a missing element
        }
        if (isset($this->shared[$i])) {
            $this->buildSlot($i);
            return $this->slots[$i];
        }
        $raw = $this->values[$i];
        if ($raw === null || is_scalar($raw) || $raw === Js::Undefined) {
            $this->done[$i] = true;
            return $this->hydrated[$i] = $raw;
        }
        if (self::isObjectEntry($raw)) {
            return $this->assoc ? $this->hydrateAssocObject($i, $raw) : $this->hydrateObject($i, $raw);
        }
        if (!is_array($raw)) {
            throw self::invalid();
        }
        $first = $raw[0] ?? null;
        if (is_string($first)) {
            return $this->hydrateTagged($i, $raw);
        }
        if ((is_int($first) || is_float($first)) && $first == -7) {
            return $this->hydrateSparse($i, $raw);
        }
        if ($this->assoc) {
            if (isset($this->building[$i])) {
                throw new ParseException('Cannot read a circular reference into PHP arrays; leave $assoc off');
            }
            $this->building[$i] = true;
        }
        $array = $raw === [] ? [] : array_fill(0, count($raw), Js::Hole);
        foreach ($raw as $k => $n) {
            if ((is_int($n) || is_float($n)) && $n == -2) {
                continue;
            }
            $value = &$this->child($n, $isRef);
            if ($isRef) {
                $array[$k] = &$value;
            } else {
                $array[$k] = $value;
            }
            unset($value);
        }
        unset($this->building[$i]);
        $this->done[$i] = true;
        return $this->hydrated[$i] = $array;
    }

    private function buildSlot(int $i): void
    {
        if (isset($this->done[$i])) {
            return;
        }
        $this->done[$i] = true;
        $raw = $this->values[$i];
        $this->slots[$i] = $raw === [] ? [] : array_fill(0, count($raw), Js::Hole);
        $array = &$this->slots[$i];
        foreach ($raw as $k => $n) {
            if ((is_int($n) || is_float($n)) && $n == -2) {
                continue;
            }
            $value = &$this->child($n, $isRef);
            if ($isRef) {
                $array[$k] = &$value;
            } else {
                $array[$k] = $value;
            }
            unset($value);
        }
        unset($array);
    }

    private function hydrateObject(int $i, mixed $raw): \stdClass
    {
        $obj = new \stdClass();
        $this->hydrated[$i] = $obj;
        $this->done[$i] = true;
        $props = self::props($raw);
        foreach (Json::order(array_keys($props)) as $key) {
            if ($key === '__proto__') {
                throw new ParseException('Cannot parse an object with a `__proto__` property');
            }
            $this->setProperty($obj, $key, $props[$key]);
        }
        return $obj;
    }

    private function setProperty(\stdClass $obj, string $key, mixed $n): void
    {
        $value = &$this->child($n, $isRef);
        try {
            if ($isRef) {
                $obj->{$key} = &$value;
            } else {
                $obj->{$key} = $value;
            }
        } catch (\Error $e) {
            throw new ParseException("Cannot read the key \"$key\" into a PHP object; use \$assoc", 0, $e);
        }
    }

    /** @return array<int|string, mixed> */
    private function hydrateAssocObject(int $i, mixed $raw): array
    {
        if (isset($this->building[$i])) {
            throw new ParseException('Cannot read a circular reference into PHP arrays; leave $assoc off');
        }
        $this->building[$i] = true;
        $out = [];
        $props = self::props($raw);
        foreach (Json::order(array_keys($props)) as $key) {
            if ($key === '__proto__') {
                throw new ParseException('Cannot parse an object with a `__proto__` property');
            }
            $out[$key] = $this->hydrate($props[$key]);
        }
        unset($this->building[$i]);
        $this->done[$i] = true;
        return $this->hydrated[$i] = $out;
    }

    private function hydrateSparse(int $i, array $raw): SparseArray
    {
        $length = self::idx($raw[1] ?? null);
        if ($length === null || $length > self::MAX_ARRAY_LEN) {
            throw self::invalid();
        }
        $sparse = new SparseArray($length);
        $this->hydrated[$i] = $sparse;
        $this->done[$i] = true;
        $set = \Closure::bind(function (int $at, mixed &$value, bool $isRef): void {
            if ($isRef) {
                $this->items[$at] = &$value;
            } else {
                $this->items[$at] = $value;
            }
        }, $sparse, SparseArray::class);
        $n = count($raw);
        for ($j = 2; $j < $n; $j += 2) {
            $at = self::idx($raw[$j]);
            if ($at === null || $at >= $length) {
                throw self::invalid();
            }
            $value = &$this->child(array_key_exists($j + 1, $raw) ? $raw[$j + 1] : -1, $isRef);
            $set($at, $value, $isRef);
            unset($value);
        }
        return $sparse;
    }

    private function hydrateTagged(int $i, array $raw): mixed
    {
        $type = $raw[0];
        $arg = array_key_exists(1, $raw) ? $raw[1] : Js::Undefined;
        if (isset($this->revivers[$type])) {
            return $this->revive($i, $this->revivers[$type], $arg);
        }
        switch ($type) {
            case 'Set':
                $set = new JsSet();
                $this->hydrated[$i] = $set;
                $this->done[$i] = true;
                $add = \Closure::bind(function (mixed &$value, bool $isRef): void {
                    if (!$isRef) {
                        $this->add($value);
                        return;
                    }
                    $this->index[Key::of($value)] = count($this->items);
                    $this->items[] = &$value;
                }, $set, JsSet::class);
                $n = count($raw);
                for ($j = 1; $j < $n; $j++) {
                    $value = &$this->child($raw[$j], $isRef);
                    $add($value, $isRef);
                    unset($value);
                }
                return $set;

            case 'Map':
                $map = new JsMap();
                $this->hydrated[$i] = $map;
                $this->done[$i] = true;
                $put = \Closure::bind(function (mixed &$key, bool $keyRef, mixed &$value, bool $valueRef): void {
                    if (!$keyRef) {
                        $key = Key::normalize($key);
                    }
                    $k = Key::of($key);
                    if (isset($this->index[$k])) {
                        $at = $this->index[$k];
                    } else {
                        if (is_object($key)) {
                            $this->objects[] = $key;
                        }
                        $at = $this->index[$k] = count($this->keys);
                        if ($keyRef) {
                            $this->keys[$at] = &$key;
                        } else {
                            $this->keys[$at] = $key;
                        }
                    }
                    if ($valueRef) {
                        $this->values[$at] = &$value;
                    } else {
                        $this->values[$at] = $value;
                    }
                }, $map, JsMap::class);
                $n = count($raw);
                for ($j = 1; $j < $n; $j += 2) {
                    $key = &$this->child($raw[$j], $keyRef);
                    $value = &$this->child(array_key_exists($j + 1, $raw) ? $raw[$j + 1] : -1, $valueRef);
                    $put($key, $keyRef, $value, $valueRef);
                    unset($key, $value);
                }
                return $map;

            case 'null':
                if ($this->assoc) {
                    return $this->hydrateAssocNull($i, $raw);
                }
                $obj = new NullObject();
                $this->hydrated[$i] = $obj;
                $this->done[$i] = true;
                $n = count($raw);
                for ($j = 1; $j < $n; $j += 2) {
                    $key = $raw[$j];
                    if (!is_string($key)) {
                        throw new ParseException('Cannot parse an object with a non-string key');
                    }
                    if ($key === '__proto__') {
                        throw new ParseException('Cannot parse an object with a `__proto__` property');
                    }
                    $this->setProperty($obj, $key, array_key_exists($j + 1, $raw) ? $raw[$j + 1] : -1);
                }
                return $obj;
        }

        $value = $this->builtin($type, $raw, $arg);
        $this->done[$i] = true;
        return $this->hydrated[$i] = $value;
    }

    /** @return array<string, mixed> */
    private function hydrateAssocNull(int $i, array $raw): array
    {
        if (isset($this->building[$i])) {
            throw new ParseException('Cannot read a circular reference into PHP arrays; leave $assoc off');
        }
        $this->building[$i] = true;
        $out = [];
        $n = count($raw);
        for ($j = 1; $j < $n; $j += 2) {
            $key = $raw[$j];
            if (!is_string($key)) {
                throw new ParseException('Cannot parse an object with a non-string key');
            }
            if ($key === '__proto__') {
                throw new ParseException('Cannot parse an object with a `__proto__` property');
            }
            $out[$key] = $this->hydrate(array_key_exists($j + 1, $raw) ? $raw[$j + 1] : -1);
        }
        unset($this->building[$i]);
        $this->done[$i] = true;
        return $this->hydrated[$i] = $out;
    }

    private function revive(int $index, callable $reviver, mixed $i): mixed
    {
        if (!(is_int($i) || is_float($i))) {
            // written by a built-in type: pass the payload itself to the reviver
            $this->values[] = $i;
            $i = count($this->values) - 1;
        }
        $at = self::idx($i);
        if ($at !== null && isset($this->done[$at])) {
            $this->done[$index] = true;
            return $this->hydrated[$index] = $reviver(isset($this->shared[$at]) ? $this->slots[$at] : $this->hydrated[$at]);
        }
        $this->hydrating ??= [];
        $key = $at ?? -1;
        if (isset($this->hydrating[$key])) {
            throw new ParseException('Invalid circular reference');
        }
        $this->hydrating[$key] = true;
        $result = $reviver($this->hydrate($i));
        unset($this->hydrating[$key]);
        $this->done[$index] = true;
        return $this->hydrated[$index] = $result;
    }

    private function getRaw(mixed $index): mixed
    {
        $i = self::idx($index);
        if ($i === null || $i > 4294967294 || $i >= count($this->values)) {
            throw self::invalid();
        }
        return $this->values[$i];
    }

    private function builtin(string $type, array $raw, mixed $arg): mixed
    {
        switch ($type) {
            case 'Date':
                return Dates::fromJs($arg);

            case 'RegExp':
                $flags = array_key_exists(2, $raw) ? $raw[2] : Js::Undefined;
                try {
                    return new JsRegExp(
                        $arg === Js::Undefined ? '' : self::toJsString($arg),
                        $flags === Js::Undefined ? '' : self::toJsString($flags)
                    );
                } catch (\InvalidArgumentException $e) {
                    throw new ParseException($e->getMessage(), 0, $e);
                }

            case 'Object':
                $boxable = (is_int($arg) || is_float($arg)) && in_array((int) $arg, [-3, -4, -5, -6], true)
                    && floor((float) $arg) === (float) $arg;
                if (!$boxable) {
                    $wrapped = $this->getRaw($arg);
                    $isBigint = is_array($wrapped) && ($wrapped[0] ?? null) === 'BigInt';
                    if (($wrapped === null || is_array($wrapped) || $wrapped instanceof \stdClass) && !$isBigint) {
                        throw self::invalid();
                    }
                }
                $value = $this->hydrate($arg);
                if (!(is_scalar($value) || $value instanceof BigInt)) {
                    throw self::invalid();
                }
                return new Boxed($value);

            case 'BigInt':
                return BigInt::fromJs($arg === Js::Undefined ? 'undefined' : $arg);

            case 'ArrayBuffer':
                if (!is_string($arg)) {
                    throw new ParseException('Invalid ArrayBuffer encoding');
                }
                return new ArrayBuffer((string) base64_decode($arg));

            case 'URL':
                $href = $arg === Js::Undefined ? 'undefined' : self::toJsString($arg);
                if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $href) !== 1) {
                    throw new ParseException('Invalid URL');
                }
                return new Url($href);

            case 'URLSearchParams':
                $query = $arg === Js::Undefined || $arg === null ? '' : self::toJsString($arg);
                return new UrlSearchParams(str_starts_with($query, '?') ? substr($query, 1) : $query);
        }
        if (isset(TypedArray::KINDS[$type])) {
            $buffer = $this->getRaw($arg);
            if (!is_array($buffer) || ($buffer[0] ?? null) !== 'ArrayBuffer') {
                throw self::invalid();
            }
            $buffer = $this->hydrate($arg);
            if (!$buffer instanceof ArrayBuffer) {
                throw self::invalid();
            }
            try {
                if (!array_key_exists(2, $raw)) {
                    return new TypedArray($type, $buffer);
                }
                $offset = self::toIndex($raw[2]);
                $length = array_key_exists(3, $raw) ? self::toIndex($raw[3]) : null;
                return new TypedArray($type, $buffer, $offset, $length);
            } catch (\InvalidArgumentException $e) {
                throw new ParseException($e->getMessage(), 0, $e);
            }
        }
        if (in_array($type, Temporal::KINDS, true)) {
            return new Temporal($type, $arg === Js::Undefined ? 'undefined' : self::toJsString($arg));
        }
        throw new ParseException("Unknown type $type");
    }

    /** JavaScript's ToIndex() for typed array offsets and lengths. */
    private static function toIndex(mixed $value): int
    {
        if ($value === null || $value === false) {
            return 0;
        }
        if ($value === true) {
            return 1;
        }
        if (is_int($value) || is_float($value)) {
            if (is_nan((float) $value)) {
                return 0;
            }
            $n = $value < 0 ? ceil($value) : floor($value);
            if ($n < 0 || $n > 9007199254740991) {
                throw new \InvalidArgumentException('Invalid typed array length: ' . Json::number($value));
            }
            return (int) $n;
        }
        throw new \InvalidArgumentException('Invalid typed array length');
    }

    /** String(value) for JSON values. */
    private static function toJsString(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value === null => 'null',
            $value === true => 'true',
            $value === false => 'false',
            is_int($value), is_float($value) => Json::number($value),
            is_array($value) && array_is_list($value) => implode(',', array_map(
                static fn (mixed $v): string => $v === null ? '' : self::toJsString($v),
                $value
            )),
            default => '[object Object]',
        };
    }
}
