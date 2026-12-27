<?php

declare(strict_types=1);

namespace Devalue\Internal;

use Devalue\BigInt;
use Devalue\Js;

/**
 * @internal
 *
 * Map and Set keys that compare the way JavaScript's SameValueZero does:
 * strings, numbers, booleans, null, undefined and bigints by value (NaN
 * equals NaN, -0 equals 0); objects by identity. PHP arrays have no
 * identity, so an array key never matches another, just as [] !== [] in
 * JavaScript.
 */
final class Key
{
    private static int $arrays = 0;

    public static function of(mixed $value): string
    {
        return match (true) {
            is_string($value) => 's' . $value,
            is_int($value) => abs($value) <= Json::MAX_SAFE_INTEGER ? 'n' . $value : 'g' . $value,
            is_float($value) => is_nan($value) ? 'nan' : 'n' . Json::number($value == 0.0 ? 0.0 : $value),
            $value === true => 'true',
            $value === false => 'false',
            $value === null => 'null',
            $value === Js::Undefined || $value === Js::Hole => 'undefined',
            $value instanceof BigInt => 'g' . $value->value,
            is_object($value) => 'o' . spl_object_id($value),
            default => 'a' . (++self::$arrays),
        };
    }

    /** -0 becomes 0, as Map and Set store it. */
    public static function normalize(mixed $value): mixed
    {
        return is_float($value) && $value == 0.0 ? 0.0 : $value;
    }
}
