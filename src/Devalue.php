<?php

declare(strict_types=1);

namespace Devalue;

use Devalue\Internal\Json;
use Devalue\Internal\Stringifier;
use Devalue\Internal\Unflattener;

/**
 * Reads and writes devalue payloads (https://github.com/sveltejs/devalue),
 * the format SvelteKit uses for page data and form actions. It keeps what
 * JSON loses: dates, Map, Set, bigints, undefined, NaN, typed arrays and
 * repeated or circular references.
 *
 *     $text = Devalue::stringify(['when' => new DateTimeImmutable('2026-01-02'), 'tags' => new JsSet(['a'])]);
 *     // [{"when":1,"tags":2},["Date","2026-01-02T00:00:00.000Z"],["Set",3],"a"]
 *     $data = Devalue::parse($text);
 *     $data->when;   // DateTimeImmutable
 */
final class Devalue
{
    public const VERSION = '0.1.0';

    /**
     * Writes $value as devalue.stringify() would: the same text, byte for byte.
     *
     * Lists become arrays and other PHP arrays objects (use new \stdClass()
     * for an empty object). $reducers maps a custom type's name to a function
     * that returns something truthy for values of that type, as in devalue.
     *
     * @param array<string, callable(mixed): mixed> $reducers
     * @throws DevalueException for a value devalue cannot write
     */
    public static function stringify(mixed $value, array $reducers = []): string
    {
        return Stringifier::run($value, $reducers);
    }

    /**
     * Reads text written by devalue.stringify().
     *
     * Objects come back as \stdClass and arrays as PHP arrays, as with
     * json_decode(); a shared or circular array stays one array through PHP
     * references. With $assoc = true objects come back as associative arrays
     * instead, shared values are copied and circular ones are refused.
     *
     * @param array<string, callable(mixed): mixed> $revivers custom type name => function that rebuilds it
     * @throws ParseException for text devalue would refuse
     */
    public static function parse(string $text, array $revivers = [], bool $assoc = false): mixed
    {
        try {
            $parsed = Json::decode($text);
        } catch (\JsonException $e) {
            throw new ParseException($e->getMessage(), 0, $e);
        }
        return Unflattener::run($parsed, $revivers, $assoc);
    }

    /**
     * Rebuilds a value from devalue's already-decoded JSON, such as the
     * "data" of a node in a SvelteKit __data.json response. Decode with
     * json_decode($body) (objects as \stdClass): json_decode($body, true)
     * cannot tell {} from [] or {"0": 1} from [1].
     *
     * @param array<string, callable(mixed): mixed> $revivers
     * @throws ParseException for data devalue would refuse
     */
    public static function unflatten(mixed $parsed, array $revivers = [], bool $assoc = false): mixed
    {
        return Unflattener::run($parsed, $revivers, $assoc);
    }
}
