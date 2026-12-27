<?php

declare(strict_types=1);

namespace Devalue\Internal;

use Devalue\ArrayBuffer;
use Devalue\BigInt;
use Devalue\Boxed;
use Devalue\DevalueException;
use Devalue\Js;
use Devalue\JsArray;
use Devalue\JsDate;
use Devalue\JsMap;
use Devalue\JsRegExp;
use Devalue\JsSet;
use Devalue\NullObject;
use Devalue\SparseArray;
use Devalue\Temporal;
use Devalue\TypedArray;
use Devalue\Url;
use Devalue\UrlSearchParams;

/**
 * @internal
 *
 * A port of devalue's stringify. PHP arrays have no identity, so an array
 * is written once per place it appears, except where the same array sits in
 * several places through a PHP reference (as Devalue::parse() returns
 * shared and circular arrays): those are written once, like JavaScript's.
 */
final class Stringifier
{
    private const UNDEFINED = -1;
    private const HOLE = -2;
    private const NAN = -3;
    private const POSITIVE_INFINITY = -4;
    private const NEGATIVE_INFINITY = -5;
    private const NEGATIVE_ZERO = -6;
    private const SPARSE = -7;

    /** @var list<string> */
    private array $stringified = [];
    /** @var array<string, int> */
    private array $indexes = [];
    /** @var list<mixed> values kept alive so object ids stay unique */
    private array $keep = [];
    /** @var list<mixed> the path to the value being written */
    private array $keys = [];
    /** @var list<array{string, callable}> */
    private array $reducers = [];
    private object $mapKey;
    private int $p = 0;

    /** @param array<string, callable> $reducers */
    private function __construct(private readonly mixed $root, array $reducers)
    {
        foreach ($reducers as $name => $fn) {
            $this->reducers[] = [(string) $name, $fn];
        }
        $this->mapKey = new \stdClass();
    }

    /** @param array<string, callable> $reducers */
    public static function run(mixed $value, array $reducers): string
    {
        $self = new self($value, $reducers);
        $index = $self->flatten($value);
        if ($index < 0) {
            return (string) $index;
        }
        return '[' . implode(',', $self->stringified) . ']';
    }

    /** The id of the PHP reference a JsArray keeps its elements in, if it shares them. */
    private static function storageRef(JsArray $array): ?string
    {
        $props = (array) $array;
        return self::refId($props, "\0" . JsArray::class . "\0items");
    }

    private static function refId(array $array, int|string $key): ?string
    {
        return \ReflectionReference::fromArrayElement($array, $key)?->getId();
    }

    private function error(string $message, mixed $thing): DevalueException
    {
        $path = '';
        $n = count($this->keys);
        for ($i = 0; $i < $n; $i++) {
            $segment = $this->keys[$i];
            if ($segment === $this->mapKey) {
                $key = $this->keys[++$i];
                $primitive = $key === null || is_scalar($key) || $key instanceof BigInt || $key === Js::Undefined;
                $path .= '.get(' . ($primitive ? $this->primitive($key) : '...') . ')';
            } elseif (is_int($segment)) {
                $path .= "[$segment]";
            } elseif (preg_match('/^[a-zA-Z_$][a-zA-Z_$0-9]*$/D', $segment) === 1) {
                $path .= '.' . $segment;
            } else {
                $path .= '[' . Json::quoteJson($segment) . ']';
            }
        }
        return new DevalueException($message, $path, $thing, $this->root);
    }

    private function identity(mixed $thing, ?string $ref): ?string
    {
        return match (true) {
            $thing === null => 'null',
            $thing === true => 'true',
            $thing === false => 'false',
            is_string($thing) => 's' . $thing,
            is_int($thing) => abs($thing) <= Json::MAX_SAFE_INTEGER ? 'n' . $thing : 'g' . $thing,
            is_float($thing) => 'n' . Json::number($thing),
            $thing instanceof BigInt => 'g' . $thing->value,
            $thing instanceof JsArray => $ref === null ? 'o' . spl_object_id($thing) : 'r' . $ref,
            is_object($thing) => 'o' . spl_object_id($thing),
            is_array($thing) => $ref === null ? null : 'r' . $ref,
            default => null,
        };
    }

    private static function truthy(mixed $value): bool
    {
        return match (true) {
            $value === null, $value === false, $value === Js::Undefined, $value === Js::Hole => false,
            is_int($value) => $value !== 0,
            is_float($value) => !($value == 0.0 || is_nan($value)),
            is_string($value) => $value !== '',
            $value instanceof BigInt => $value->value !== '0',
            default => true,
        };
    }

    private function flatten(mixed $thing, ?string $ref = null): int
    {
        if ($thing === Js::Undefined || $thing === Js::Hole) {
            return self::UNDEFINED;
        }
        if (is_float($thing)) {
            if (is_nan($thing)) {
                return self::NAN;
            }
            if ($thing === INF) {
                return self::POSITIVE_INFINITY;
            }
            if ($thing === -INF) {
                return self::NEGATIVE_INFINITY;
            }
            if ($thing == 0.0 && fdiv(1, $thing) < 0) {
                return self::NEGATIVE_ZERO;
            }
        }
        if ($thing instanceof JsArray) {
            $ref = self::storageRef($thing);
        }
        $id = $this->identity($thing, $ref);
        if ($id !== null && isset($this->indexes[$id])) {
            return $this->indexes[$id];
        }
        $index = $this->p++;
        if ($id !== null) {
            $this->indexes[$id] = $index;
        }
        $this->keep[] = $thing;
        $this->stringified[$index] = '';

        foreach ($this->reducers as [$name, $fn]) {
            $reduced = $fn($thing);
            if (self::truthy($reduced)) {
                $this->stringified[$index] = '[' . Json::quote($name) . ',' . $this->flatten($reduced) . ']';
                return $index;
            }
        }

        $this->stringified[$index] = $this->write($thing);
        return $index;
    }

    private function primitive(mixed $thing): string
    {
        return match (true) {
            $thing === null => 'null',
            $thing === true => 'true',
            $thing === false => 'false',
            $thing === Js::Undefined => (string) self::UNDEFINED,
            is_string($thing) => Json::quote($thing),
            is_int($thing) => abs($thing) <= Json::MAX_SAFE_INTEGER ? (string) $thing : '["BigInt","' . $thing . '"]',
            $thing instanceof BigInt => '["BigInt","' . $thing->value . '"]',
            is_float($thing) && $thing == 0.0 && fdiv(1, $thing) < 0 => (string) self::NEGATIVE_ZERO,
            is_float($thing) => Json::number($thing),
            default => '',
        };
    }

    private function write(mixed $thing): string
    {
        if ($thing === null || is_scalar($thing) || $thing instanceof BigInt) {
            return $this->primitive($thing);
        }
        if (is_array($thing)) {
            return array_is_list($thing) ? $this->writeArray($thing, count($thing)) : $this->writeObject($thing, false);
        }
        if (!is_object($thing)) {
            throw $this->error('Cannot stringify arbitrary non-POJOs', $thing);
        }
        return match (true) {
            $thing instanceof NullObject => $this->writeObject((array) $thing, true),
            $thing instanceof \stdClass => $this->writeObject((array) $thing, false),
            $thing instanceof Boxed => '["Object",' . $this->flatten($thing->value) . ']',
            $thing instanceof \DateTimeInterface => '["Date","' . Dates::toIso($thing) . '"]',
            $thing instanceof JsDate => '["Date",' . Json::quote($thing->text) . ']',
            $thing instanceof Url => '["URL",' . Json::quote($thing->href) . ']',
            $thing instanceof UrlSearchParams => '["URLSearchParams",' . Json::quote($thing->query) . ']',
            $thing instanceof JsRegExp => $thing->flags === ''
                ? '["RegExp",' . Json::quote($thing->source) . ']'
                : '["RegExp",' . Json::quote($thing->source) . ',"' . $thing->flags . '"]',
            $thing instanceof Temporal => '["' . $thing->kind . '",' . Json::quote($thing->text) . ']',
            $thing instanceof JsSet => $this->writeSet($thing),
            $thing instanceof JsMap => $this->writeMap($thing),
            $thing instanceof ArrayBuffer => '["ArrayBuffer","' . base64_encode($thing->bytes) . '"]',
            $thing instanceof TypedArray => $this->writeView($thing),
            $thing instanceof SparseArray => $this->writeSparse($thing),
            $thing instanceof JsArray => $this->writeArray($thing->toArray(), count($thing)),
            $thing instanceof \Closure => throw $this->error('Cannot stringify a function', $thing),
            $thing instanceof \BackedEnum => $this->primitive($thing->value),
            $thing instanceof \JsonSerializable => $this->writeReplacement($thing->jsonSerialize()),
            default => throw $this->error('Cannot stringify arbitrary non-POJOs', $thing),
        };
    }

    /** What a JsonSerializable object stands for, written in its place. */
    private function writeReplacement(mixed $value): string
    {
        if ($value === Js::Undefined || (is_float($value) && (is_nan($value) || is_infinite($value)))) {
            return 'null';
        }
        return $this->write($value);
    }

    /** @return array{list<mixed>, list<mixed>} the map's keys and values, references intact */
    private static function mapRows(JsMap $map): array
    {
        return \Closure::bind(fn (): array => [$this->keys, $this->values], $map, JsMap::class)();
    }

    private function writeMap(JsMap $map): string
    {
        [$keys, $values] = self::mapRows($map);
        $out = '["Map"';
        foreach ($keys as $i => $key) {
            $this->keys[] = $this->mapKey;
            $this->keys[] = $key;
            $out .= ',' . $this->flatten($key, self::refId($keys, $i)) . ',' . $this->flatten($values[$i], self::refId($values, $i));
            array_pop($this->keys);
            array_pop($this->keys);
        }
        return $out . ']';
    }

    private function writeSet(JsSet $set): string
    {
        $items = \Closure::bind(fn (): array => $this->items, $set, JsSet::class)();
        $out = '["Set"';
        foreach ($items as $i => $item) {
            $out .= ',' . $this->flatten($item, self::refId($items, $i));
        }
        return $out . ']';
    }

    private function writeView(TypedArray $view): string
    {
        $out = '["' . $view->kind . '",' . $this->flatten($view->buffer);
        if ($view->byteLength() !== $view->buffer->byteLength()) {
            $out .= ',' . $view->byteOffset . ',' . $view->length;
        }
        return $out . ']';
    }

    /** @param array<int|string, mixed> $props */
    private function writeObject(array $props, bool $nullProto): string
    {
        $parts = [];
        $actual = [];
        foreach (array_keys($props) as $k) {
            $actual[(string) $k] = $k;
        }
        foreach (Json::order(array_keys($props)) as $key) {
            if ($key === '__proto__') {
                throw $this->error('Cannot stringify objects with __proto__ keys', $props);
            }
            $k = $actual[$key];
            $this->keys[] = $key;
            $index = $this->flatten($props[$k], self::refId($props, $k));
            array_pop($this->keys);
            $parts[] = $nullProto ? Json::quote($key) . ',' . $index : Json::quote($key) . ':' . $index;
        }
        if ($nullProto) {
            return '["null"' . ($parts === [] ? '' : ',' . implode(',', $parts)) . ']';
        }
        return '{' . implode(',', $parts) . '}';
    }

    private function writeSparse(SparseArray $sparse): string
    {
        $items = \Closure::bind(fn (): array => $this->items, $sparse, SparseArray::class)();
        return $this->writeArray($items, $sparse->length);
    }

    /** @param array<int, mixed> $items index => value, Js::Hole for empty slots */
    private function writeArray(array $items, int $length): string
    {
        $parts = [];
        $written = []; // PHP arrays have no identity: remember what each slot became
        $mostlyDense = false;
        for ($i = 0; $i < $length; $i++) {
            if (array_key_exists($i, $items) && $items[$i] !== Js::Hole) {
                $this->keys[] = $i;
                $parts[] = $written[$i] = $this->flatten($items[$i], self::refId($items, $i));
                array_pop($this->keys);
            } elseif ($mostlyDense) {
                $parts[] = self::HOLE;
            } else {
                $filled = [];
                foreach ($items as $k => $v) {
                    if ($v !== Js::Hole && $k < $length) {
                        $filled[] = $k;
                    }
                }
                sort($filled);
                $digits = strlen((string) $length);
                $holeCost = ($length - count($filled)) * 3;
                $sparseCost = 4 + $digits + count($filled) * ($digits + 1);
                if ($holeCost > $sparseCost) {
                    $out = '[' . self::SPARSE . ',' . $length;
                    foreach ($filled as $k) {
                        $this->keys[] = $k;
                        $out .= ',' . $k . ',' . ($written[$k] ?? $this->flatten($items[$k], self::refId($items, $k)));
                        array_pop($this->keys);
                    }
                    return $out . ']';
                }
                $mostlyDense = true;
                $parts[] = self::HOLE;
            }
        }
        return '[' . implode(',', $parts) . ']';
    }
}
