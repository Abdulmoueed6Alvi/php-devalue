<?php

declare(strict_types=1);

namespace Devalue\Tests;

use Devalue\ArrayBuffer;
use Devalue\BigInt;
use Devalue\Boxed;
use Devalue\Devalue;
use Devalue\DevalueException;
use Devalue\Js;
use Devalue\JsArray;
use Devalue\JsDate;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

enum Status: string
{
    case Draft = 'draft';
}

final class Money implements \JsonSerializable
{
    public function __construct(private int $cents)
    {
    }

    public function jsonSerialize(): array
    {
        return ['cents' => $this->cents];
    }
}

final class DevalueTest extends TestCase
{
    public function testReadmeExample(): void
    {
        $text = Devalue::stringify([
            'when' => new \DateTimeImmutable('2026-01-02T00:00:00Z'),
            'tags' => new JsSet(['a', 'b']),
            'views' => new BigInt('1180591620717411303424'),
        ]);
        self::assertSame(
            '[{"when":1,"tags":2,"views":5},["Date","2026-01-02T00:00:00.000Z"],["Set",3,4],"a","b",'
            . '["BigInt","1180591620717411303424"]]',
            $text
        );
        $value = Devalue::parse($text);
        self::assertInstanceOf(\DateTimeImmutable::class, $value->when);
        self::assertSame(['a', 'b'], $value->tags->toArray());
        self::assertSame('1180591620717411303424', (string) $value->views);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function primitives(): iterable
    {
        yield 'null' => [null, '[null]'];
        yield 'true' => [true, '[true]'];
        yield 'int' => [42, '[42]'];
        yield 'float' => [0.1, '[0.1]'];
        yield 'big float' => [1e21, '[1e+21]'];
        yield 'tiny float' => [5e-324, '[5e-324]'];
        yield 'whole float' => [2.0, '[2]'];
        yield 'string' => ['hi', '["hi"]'];
        yield 'undefined' => [Js::Undefined, '-1'];
        yield 'NaN' => [NAN, '-3'];
        yield 'Infinity' => [INF, '-4'];
        yield '-Infinity' => [-INF, '-5'];
        yield '-0' => [-0.0, '-6'];
        yield 'int beyond 2**53' => [9007199254740993, '[["BigInt","9007199254740993"]]'];
        yield 'safe int' => [9007199254740991, '[9007199254740991]'];
        yield 'script' => ['</script><script>', '["\u003C/script>\u003Cscript>"]'];
        yield 'separators' => ["\u{2028}\u{2029}", '["\u2028\u2029"]'];
        yield 'lone surrogate' => ["\xED\xA0\x80", '["\ud800"]'];
        yield 'emoji' => ['😀', '["😀"]'];
    }

    #[DataProvider('primitives')]
    public function testPrimitives(mixed $value, string $text): void
    {
        self::assertSame($text, Devalue::stringify($value));
        $back = Devalue::parse($text);
        if (is_float($value) && is_nan($value)) {
            self::assertNan($back);
        } elseif (is_float($value) && floor($value) === $value && abs($value) < 1e15 && $value != 0.0) {
            self::assertSame((int) $value, $back, 'whole numbers come back as ints, as from JSON');
        } elseif (is_int($value) && abs($value) > 9007199254740991) {
            self::assertEquals(new BigInt($value), $back);
        } else {
            self::assertSame($value, $back);
        }
    }

    public function testArraysAndObjects(): void
    {
        self::assertSame('[[1,2],10,20]', Devalue::stringify([10, 20]));
        self::assertSame('[[]]', Devalue::stringify([]));
        self::assertSame('[{}]', Devalue::stringify(new \stdClass()));
        self::assertSame('[{"2":1,"10":2,"b":3},"y","x","z"]', Devalue::stringify(['b' => 'z', 10 => 'x', 2 => 'y']));
        self::assertSame('[[1,-2,2],1,3]', Devalue::stringify([1, Js::Hole, 3]));
        self::assertSame('["a"]', Devalue::stringify('a'));
        $obj = Devalue::parse('[{"0":1,"":2},"zero","empty"]');
        self::assertSame(['0' => 'zero', '' => 'empty'], (array) $obj);
        self::assertSame('[{"0":1,"":2},"zero","empty"]', Devalue::stringify($obj));
    }

    public function testRepeatedStringsAreWrittenOnce(): void
    {
        self::assertSame('[[1,1,1],"same"]', Devalue::stringify(['same', 'same', 'same']));
        self::assertSame('[[1,1],2]', Devalue::stringify([2, 2.0]));
    }

    public function testSharedAndCircularReferences(): void
    {
        $a = Devalue::parse('[{"x":1,"y":1},[2],"v"]');
        self::assertSame(['v'], $a->x);
        $a->x[] = 'w';
        self::assertSame(['v', 'w'], $a->y, 'a shared array stays one array');
        self::assertSame('[{"x":1,"y":1},[2,3],"v","w"]', Devalue::stringify($a));

        $cycle = Devalue::parse('[{"self":0,"name":1},"c"]');
        self::assertSame($cycle, $cycle->self);

        $root = Devalue::parse('[[1,0],"r"]');
        self::assertInstanceOf(JsArray::class, $root);
        self::assertSame('r', $root[0]);
        self::assertCount(2, $root);
        self::assertSame('[[1,0],"r"]', Devalue::stringify($root));

        $tags = new JsArray(['php', 'js']);
        self::assertSame('[[1,1],[2,3],"php","js"]', Devalue::stringify([$tags, $tags]));
    }

    public function testAssocMode(): void
    {
        $value = Devalue::parse('[{"a":1,"b":2,"c":4},[3],{},"x",["null","k",3]]', [], true);
        self::assertSame(['a' => ['x'], 'b' => [], 'c' => ['k' => 'x']], $value);

        $shared = Devalue::parse('[{"x":1,"y":1},[2],"v"]', [], true);
        self::assertSame(['x' => ['v'], 'y' => ['v']], $shared);

        $this->expectException(ParseException::class);
        Devalue::parse('[{"self":0}]', [], true);
    }

    public function testUnflattenTakesJsonDecodeOutput(): void
    {
        $body = '{"type":"data","nodes":[{"type":"data","data":[{"post":1},{"title":2,"at":3},"Hi",["Date","2026-12-02T10:00:00.000Z"]]}]}';
        $node = json_decode($body)->nodes[0];
        $data = Devalue::unflatten($node->data);
        self::assertSame('Hi', $data->post->title);
        self::assertSame('2026-12-02T10:00:00+00:00', $data->post->at->format('c'));

        $assoc = json_decode($body, true)['nodes'][0]['data'];
        self::assertSame('Hi', Devalue::unflatten($assoc)->post->title);
    }

    public function testDates(): void
    {
        $date = new \DateTime('2026-12-20 11:30:15.123456', new \DateTimeZone('Asia/Karachi'));
        self::assertSame('[["Date","2026-12-20T06:30:15.123Z"]]', Devalue::stringify($date));
        self::assertSame('[["Date","+010000-01-01T00:00:00.000Z"]]', Devalue::stringify((new \DateTimeImmutable('@0'))->setDate(10000, 1, 1)));
        self::assertSame('[["Date","-000001-06-01T00:00:00.000Z"]]', Devalue::stringify(Devalue::parse('[["Date","-000001-06-01T00:00:00.000Z"]]')));
        self::assertSame('[["Date",""]]', Devalue::stringify(new JsDate('')));
        self::assertEquals(new JsDate(''), Devalue::parse('[["Date",""]]'));
        self::assertEquals(new JsDate(''), Devalue::parse('[["Date","2026-02-30T00:00:00.000Z"]]'));
        self::assertSame('1969-12-31T23:59:59.999Z', \Devalue\Internal\Dates::toIso(Devalue::parse('[["Date","1969-12-31T23:59:59.999Z"]]')));
        self::assertSame('2026-01-01T05:00:00.000Z', \Devalue\Internal\Dates::toIso(Devalue::parse('[["Date","2026-01-01T10:00:00+05:00"]]')));
    }

    public function testMapsAndSets(): void
    {
        $key = new \stdClass();
        $map = (new JsMap())->set($key, 'object')->set('1', 'string')->set(1, 'number')->set(-0.0, 'zero')->set(NAN, 'nan');
        self::assertSame('number', $map->get(1.0));
        self::assertSame('zero', $map->get(0));
        self::assertSame('nan', $map->get(NAN));
        self::assertSame('object', $map->get($key));
        self::assertNull($map->get(new \stdClass()));
        self::assertCount(5, $map);
        $text = Devalue::stringify($map);
        self::assertSame('[["Map",1,2,3,4,5,6,7,8,-3,9],{},"object","1","string",1,"number",0,"zero","nan"]', $text);
        $back = Devalue::parse($text);
        $keys = [];
        foreach ($back as $k => $v) {
            $keys[] = get_debug_type($k);
        }
        self::assertSame(['stdClass', 'string', 'int', 'int', 'float'], $keys);
        self::assertTrue($map->delete('1'));
        self::assertSame([$key, 1, 0.0], array_slice($map->keys(), 0, 3));

        $set = new JsSet([1, 1.0, 'a', [1], [1]]);
        self::assertCount(4, $set, 'arrays never match each other, as in JavaScript');
        self::assertTrue($set->has('a'));
        self::assertSame(['x' => 1], JsMap::fromArray(['x' => 1])->toArray());
    }

    public function testSpecialTypes(): void
    {
        $cases = [
            '[["RegExp","a\\\\/b","gi"]]' => new JsRegExp('a/b', 'ig'),
            '[["RegExp","(?:)"]]' => new JsRegExp(''),
            '[["URL","https://example.com/a%20b"]]' => new Url('https://example.com/a%20b'),
            '[["URLSearchParams","a=1&b=2"]]' => new UrlSearchParams('a=1&b=2'),
            '[["Object",1],5]' => new Boxed(5),
            '[["Object",1],["BigInt","7"]]' => new Boxed(new BigInt(7)),
            '[["Temporal.PlainDate","2026-12-27"]]' => new Temporal('Temporal.PlainDate', '2026-12-27'),
            '[["ArrayBuffer","AQID"]]' => new ArrayBuffer("\x01\x02\x03"),
            '[["null","a",1],2]' => (function () {
                $o = new NullObject();
                $o->a = 2;
                return $o;
            })(),
        ];
        foreach ($cases as $text => $value) {
            self::assertSame($text, Devalue::stringify($value));
            self::assertEquals($value, Devalue::parse($text), $text);
        }
        self::assertSame('/a.b/i', (new JsRegExp('a.b', 'i'))->toPcre());
        self::assertSame(1, preg_match(Devalue::parse('[["RegExp","^h.llo$","i"]]')->toPcre(), 'HELLO'));
        self::assertEquals(new JsRegExp('x/y', 'is'), JsRegExp::fromPcre('#x/y#si'));
        self::assertSame([['a', '1'], ['q', 'hello world']], (new UrlSearchParams('a=1&q=hello+world'))->pairs());
    }

    public function testTypedArrays(): void
    {
        $floats = TypedArray::of('Float32Array', [1.5, -2]);
        self::assertSame('[["Float32Array",1],["ArrayBuffer","AADAPwAAAMA="]]', Devalue::stringify($floats));
        self::assertSame([1.5, -2.0], Devalue::parse(Devalue::stringify($floats))->toArray());

        $buffer = new ArrayBuffer(str_repeat("\x00", 8));
        $view = new TypedArray('Uint8Array', $buffer, 2, 4);
        $whole = new TypedArray('Float64Array', $buffer);
        $text = Devalue::stringify([$view, $whole]);
        self::assertSame('[[1,3],["Uint8Array",2,2,4],["ArrayBuffer","AAAAAAAAAAA="],["Float64Array",2]]', $text);
        $back = Devalue::parse($text);
        self::assertSame($back[0]->buffer, $back[1]->buffer);

        self::assertEquals([new BigInt(-1), new BigInt('9223372036854775807')], TypedArray::of('BigInt64Array', [-1, PHP_INT_MAX])->toArray());
        self::assertEquals([new BigInt('18446744073709551615')], TypedArray::of('BigUint64Array', ['18446744073709551615'])->toArray());
        self::assertSame([-2, 300], TypedArray::of('Int16Array', [-2, 300])->toArray());
        self::assertSame([1.5, -0.0, INF], TypedArray::of('Float16Array', [1.5, -0.0, INF])->toArray());
        self::assertSame([0, 255], TypedArray::of('Uint8ClampedArray', [-5, 300])->toArray());

        $this->expectException(\InvalidArgumentException::class);
        new TypedArray('Float64Array', new ArrayBuffer('123'));
    }

    public function testSparseArrays(): void
    {
        $sparse = new SparseArray(1000000, [999999 => 'far']);
        self::assertSame('[[-7,1000000,999999,1],"far"]', Devalue::stringify($sparse));
        $back = Devalue::parse('[[-7,4294967295,7,1],"x"]');
        self::assertSame(4294967295, $back->length);
        self::assertSame('x', $back[7]);
        self::assertSame(Js::Hole, $back[8]);
        self::assertSame('[[-7,4,3,1],"x"]', Devalue::stringify([Js::Hole, Js::Hole, Js::Hole, 'x']));
        self::assertSame('[[1,-2,2],"a","b"]', Devalue::stringify(['a', Js::Hole, 'b']));
    }

    public function testBigInts(): void
    {
        self::assertSame('255', (string) BigInt::fromJs('0xff'));
        self::assertSame('-12', (string) BigInt::fromJs(' -012 '));
        self::assertSame('0', (string) BigInt::fromJs(''));
        self::assertSame('1000000000000000000000', (string) BigInt::fromJs(1e21));
        self::assertSame(PHP_INT_MIN, (new BigInt('-9223372036854775808'))->toInt());
        self::assertFalse((new BigInt('9223372036854775808'))->fitsInt());
        self::assertTrue((new BigInt('007'))->equals(7));
        $this->expectException(ParseException::class);
        Devalue::parse('[["BigInt","1.5"]]');
    }

    public function testCustomTypes(): void
    {
        $text = Devalue::stringify(new Vector(1, 2), Vector::reducers());
        self::assertSame('[["Vector",1],[2,3],1,2]', $text);
        self::assertEquals(new Vector(1, 2), Devalue::parse($text, Vector::revivers()));
        $revivers = ['Date' => static fn (string $iso): string => "date:$iso"];
        self::assertSame('date:2026-01-01T00:00:00.000Z', Devalue::parse('[["Date","2026-01-01T00:00:00.000Z"]]', $revivers));
    }

    public function testPhpValues(): void
    {
        self::assertSame('["draft"]', Devalue::stringify(Status::Draft));
        self::assertSame('[{"price":1},{"cents":2},250]', Devalue::stringify(['price' => new Money(250)]));
    }

    public function testErrorsSayWhere(): void
    {
        try {
            Devalue::stringify(['users' => [['name' => 'a', 'avatar' => new \SplStack()]]]);
            self::fail('no exception');
        } catch (DevalueException $e) {
            self::assertSame('Cannot stringify arbitrary non-POJOs', $e->getMessage());
            self::assertSame('.users[0].avatar', $e->path);
            self::assertInstanceOf(\SplStack::class, $e->value);
        }
        try {
            Devalue::stringify((new JsMap())->set('k', ['x-y' => static fn () => 1]));
            self::fail('no exception');
        } catch (DevalueException $e) {
            self::assertSame('Cannot stringify a function', $e->getMessage());
            self::assertSame('.get("k")["x-y"]', $e->path);
        }
        $this->expectException(DevalueException::class);
        Devalue::stringify(['__proto__' => 1]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badInput(): iterable
    {
        yield 'empty' => ['[]', 'Invalid input'];
        yield 'number root' => ['5', 'Invalid input'];
        yield 'object root' => ['{}', 'Invalid input'];
        yield 'out of range' => ['[[1]]', 'Invalid input'];
        yield 'proto' => ['[{"__proto__":1},2]', 'Cannot parse an object with a `__proto__` property'];
        yield 'null proto' => ['[["null","__proto__",0]]', 'Cannot parse an object with a `__proto__` property'];
        yield 'non-string key' => ['[["null",1,0]]', 'Cannot parse an object with a non-string key'];
        yield 'unknown' => ['[["Nope",1]]', 'Unknown type Nope'];
        yield 'buffer' => ['[["ArrayBuffer",1]]', 'Invalid ArrayBuffer encoding'];
        yield 'typed array without buffer' => ['[["Uint8Array",1],"x"]', 'Invalid input'];
        yield 'boxed object' => ['[["Object",1],{}]', 'Invalid input'];
        yield 'reviver loop' => ['[["Vector",0]]', 'Invalid circular reference'];
        yield 'sparse length' => ['[[-7,-1]]', 'Invalid input'];
        yield 'sparse index' => ['[[-7,2,5,0]]', 'Invalid input'];
        yield 'json' => ['[1,', 'invalid JSON at offset 3: unexpected character'];
        yield 'flags' => ['[["RegExp","a","gg"]]', "Invalid flags supplied to RegExp constructor 'gg'"];
    }

    #[DataProvider('badInput')]
    public function testRefusesBadInput(string $text, string $message): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);
        Devalue::parse($text, Vector::revivers());
    }

    public function testSentinelsAndOddIndexes(): void
    {
        self::assertSame([Js::Undefined, Js::Undefined], Devalue::parse('[[-1,-8]]'));
        self::assertSame(-0.0, Devalue::parse('[["Object",-6]]')->value);
        self::assertSame(['x'], Devalue::parse('[[1.0],"x"]'));
    }

    public function testDeepNestingIsFine(): void
    {
        $value = [];
        for ($i = 0; $i < 2000; $i++) {
            $value = [$value];
        }
        $text = Devalue::stringify($value);
        self::assertSame($text, Devalue::stringify(Devalue::parse($text)));
    }
}
