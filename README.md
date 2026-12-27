# devalue for PHP

Read and write [devalue](https://github.com/sveltejs/devalue) payloads in PHP.

devalue is the serializer SvelteKit uses for page data (`__data.json`), form
actions and server-rendered pages. It keeps what JSON loses: dates, `Map`,
`Set`, `bigint`, `undefined`, `NaN`, typed arrays, and repeated or circular
references. Its output looks like this:

```json
[{"post":1},{"id":2,"title":3,"published":4,"tags":5},["BigInt","1"],"Hi",
 ["Date","2026-12-02T10:00:00.000Z"],["Set",6,7],"svelte","php"]
```

This package reads that into PHP values and writes it from them, and its
output is **the same text devalue writes**, byte for byte. Use it to read a
SvelteKit app's data from PHP, or to send data to a SvelteKit front end from
a Laravel, Symfony or plain PHP backend.

```sh
composer require abdulmoueed6alvi/devalue
```

PHP 8.1+, no dependencies besides ext-mbstring.

## Quick start

```php
use Devalue\BigInt;
use Devalue\Devalue;
use Devalue\JsSet;

$text = Devalue::stringify([
    'when' => new DateTimeImmutable('2026-01-02T00:00:00Z'),
    'tags' => new JsSet(['a', 'b']),
    'views' => new BigInt('1180591620717411303424'),
]);
// [{"when":1,"tags":2,"views":5},["Date","2026-01-02T00:00:00.000Z"],["Set",3,4],"a","b",
//  ["BigInt","1180591620717411303424"]]

$value = Devalue::parse($text);
$value->when;              // DateTimeImmutable, UTC
$value->tags->has('a');    // true
(string) $value->views;    // "1180591620717411303424"
```

Objects come back as `stdClass` and arrays as PHP arrays, as with
`json_decode()`. Pass `assoc: true` to get objects as associative arrays:

```php
Devalue::parse($text, assoc: true)['when'];
```

### SvelteKit `__data.json`

`Devalue::unflatten()` takes JSON that is already decoded, which is what a
SvelteKit `__data.json` response holds:

```php
$body = json_decode(file_get_contents('https://example.com/blog/hello/__data.json'));
foreach ($body->nodes as $node) {
    if ($node->type === 'data') {
        $data = Devalue::unflatten($node->data);
    }
}
```

Decode with `json_decode($body)` (objects as `stdClass`):
`json_decode($body, true)` cannot tell `{}` from `[]` or `{"0": 1}` from `[1]`.
`examples/sveltekit-data.php` runs this on a saved response.

## Types

| JavaScript               | PHP, writing                                         | PHP, reading                   |
|--------------------------|------------------------------------------------------|--------------------------------|
| plain object             | `stdClass`, an array with string keys                | `stdClass` (array with `assoc`) |
| array                    | a list (`[]` is an empty array)                      | array                          |
| `undefined`              | `Js::Undefined`                                      | `Js::Undefined`                |
| array holes              | `Js::Hole` in a list                                 | `Js::Hole`                     |
| very sparse array        | `SparseArray`                                        | `SparseArray`                  |
| `NaN`, `±Infinity`, `-0` | float                                                | float                          |
| `bigint`                 | `BigInt`, any int beyond ±(2⁵³−1)                    | `BigInt`                       |
| `Date`                   | any `DateTimeInterface`                              | `DateTimeImmutable` in UTC     |
| invalid `Date`           | `new JsDate('')`                                     | `JsDate`                       |
| `Map`                    | `JsMap`                                              | `JsMap`                        |
| `Set`                    | `JsSet`                                              | `JsSet`                        |
| `RegExp`                 | `JsRegExp`                                           | `JsRegExp`                     |
| `URL`, `URLSearchParams` | `Url`, `UrlSearchParams`                             | `Url`, `UrlSearchParams`       |
| boxed `Object(5)`        | `Boxed`                                              | `Boxed`                        |
| `Object.create(null)`    | `NullObject` (a `stdClass`)                          | `NullObject`                   |
| typed arrays, `DataView` | `TypedArray`                                         | `TypedArray`                   |
| `ArrayBuffer`            | `ArrayBuffer`                                        | `ArrayBuffer`                  |
| `Temporal.*`             | `Temporal`                                           | `Temporal`                     |

All classes are in the `Devalue` namespace. A few PHP values are written too:
a backed enum as its value and a `JsonSerializable` object as what
`jsonSerialize()` returns. Any other object needs a reducer (below), or
`stringify()` throws a `DevalueException` whose `path` says where it was
(`.users[0].avatar`).

- `JsMap` and `JsSet` keep insertion order and match keys as JavaScript does:
  strings, numbers, booleans, `null`, `Js::Undefined` and bigints by value
  (`NaN` matches `NaN`, `-0` matches `0`), objects by identity. Iterating a
  `JsMap` gives the keys with their types: `foreach ($map as $key => $value)`.
- `TypedArray::of('Float32Array', [1.5, 2])` makes one; `toArray()` reads the
  numbers (bigints for the 64-bit kinds) and `bytes()` the bytes. Two views of
  one `ArrayBuffer` still share it after a round trip.
- `JsRegExp` keeps JavaScript's source and flags; `toPcre()` gives a pattern
  for `preg_match()` (best effort: the flags `i`, `m`, `s` and `u` carry
  over, the syntax is not translated).
- `BigInt` keeps the digits as a string, so any size works without ext-gmp;
  `toInt()` gives a PHP int when it fits.

## Shared and circular values

devalue writes a value once however many places hold it. Objects keep that
naturally. PHP arrays are values, so `parse()` shares a repeated array
through PHP references: change it in one place and the others see it, as in
JavaScript, and `stringify()` writes it once again.

```php
$data = Devalue::parse('[{"x":1,"y":1},[2],"v"]');
$data->x[] = 'w';
$data->y;     // ['v', 'w']
```

A root array that contains itself cannot be returned by value in PHP, so for
that one case `parse()` returns a `JsArray`, which works like an array
(`$a[0]`, `count()`, `foreach`, `toArray()`). Make a `JsArray` yourself to
send one array from several places: `stringify([$tags, $tags])` with
`$tags = new JsArray([...])` writes it once.

With `assoc: true` shared values are copied and a circular one throws a
`ParseException`.

## Custom types

Reducers and revivers work as in devalue:

```php
final class Vector
{
    public function __construct(public $x, public $y) {}
}

$text = Devalue::stringify(new Vector(1, 2), [
    'Vector' => fn ($v) => $v instanceof Vector ? [$v->x, $v->y] : false,
]);
// [["Vector",1],[2,3],1,2]

$vector = Devalue::parse($text, [
    'Vector' => fn (array $xy) => new Vector($xy[0], $xy[1]),
]);
```

A reducer returns something truthy (as JavaScript sees it) for values of its
type and something falsy otherwise. When a custom type holds an array that is
also used elsewhere, keep the references to keep it shared:
`fn ($v) => [&$v->x, &$v->y]` and `$vector->x = &$xy[0]`.

## Safety

- The output is safe inside a `<script>` tag: `<`, U+2028 and U+2029 are
  escaped, as devalue does.
- `parse()` refuses `__proto__` keys and invalid structure with devalue's
  messages ("Invalid input"), and a sparse array's declared length never
  allocates memory.

## Compatibility

- Format: devalue 6 (`stringify`, `parse`, `unflatten`). `uneval`, which
  writes JavaScript source, and the async and custom-operation options are
  not included.
- Tested against devalue 6.0.4 on Node 22: 40,000 random values written by
  JavaScript (holes, sparse arrays, typed array views, boxed values,
  null-prototype objects, odd keys, lone surrogates, shared and circular
  references, custom types) are read and rewritten by PHP byte for byte, and
  40,000 random values written by PHP are read by JavaScript and rewritten
  the same way.
- Strings are UTF-8. A lone UTF-16 surrogate (`"\ud800"`) is kept as its
  three-byte WTF-8 form and written back as `\ud800`.
- Whole numbers come back as PHP ints when they fit JavaScript's safe range,
  as with JSON; other numbers as floats.
- Dates in local time (no `Z` or offset) and other date texts JavaScript
  would guess at come back as `JsDate`, unchanged; devalue itself always
  writes UTC.
- `Temporal` values are kept as text (Node 22 has no `Temporal` to check them).

## Development

```sh
composer install
cd tests/js && npm install && cd ../..   # devalue 6.0.4, for the cross-language tests
vendor/bin/phpunit
```

The cross-language tests are skipped when Node.js or devalue are missing;
`DEVALUE_REQUIRE_JS=1` makes that an error, `DEVALUE_RANDOM_CASES=4000` runs
more random values and `DEVALUE_RANDOM_START` picks the first one.

## License

MIT. This is a port of devalue, also MIT licensed; see `LICENSE`.
