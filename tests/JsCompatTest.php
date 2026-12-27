<?php

declare(strict_types=1);

namespace Devalue\Tests;

use Devalue\ArrayBuffer;
use Devalue\BigInt;
use Devalue\Boxed;
use Devalue\Devalue;
use Devalue\Js;
use Devalue\JsDate;
use Devalue\JsMap;
use Devalue\JsRegExp;
use Devalue\JsSet;
use Devalue\NullObject;
use Devalue\ParseException;
use Devalue\SparseArray;
use Devalue\TypedArray;
use Devalue\Url;
use Devalue\UrlSearchParams;
use PHPUnit\Framework\TestCase;

/**
 * Compares this library with devalue 6.0.4, the JavaScript library it ports,
 * by running tests/js/compat.mjs with Node.js. Skipped when Node.js or the
 * npm package are missing (install with: cd tests/js && npm install). Set
 * DEVALUE_REQUIRE_JS=1 to make a missing setup an error, as CI does.
 */
final class JsCompatTest extends TestCase
{
    private const KEYS = ['a', 'b', 'x.y', '0', '7', '10', '01', 'é', '', '$id', '<', 'constructor'];
    private const STRINGS = ['', 'hello', '<script>', 'ü', '😀', "line\nbreak", '"q"', "\u{2028}\u{2029}", '\\', "\xED\xA0\x80"];

    private static function jsDir(): string
    {
        return __DIR__ . '/js';
    }

    private static function cases(): int
    {
        return (int) (getenv('DEVALUE_RANDOM_CASES') ?: 400);
    }

    /** The first random case, so big runs can go in batches. */
    private static function start(): int
    {
        return (int) (getenv('DEVALUE_RANDOM_START') ?: 0);
    }

    protected function setUp(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node !== '' && is_dir(self::jsDir() . '/node_modules/devalue')) {
            return;
        }
        if (getenv('DEVALUE_REQUIRE_JS') === '1') {
            self::fail('Node.js and tests/js/node_modules are required (DEVALUE_REQUIRE_JS=1)');
        }
        self::markTestSkipped('node or devalue not installed in tests/js');
    }

    /** @param list<string> $args */
    private static function runJs(string $input, array $args): mixed
    {
        $cmd = array_merge(['node', 'compat.mjs'], $args);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::jsDir());
        self::assertIsResource($proc);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), "node failed: $err");
        return json_decode((string) $out, true, 512, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE);
    }

    private static function rewrite(string $text): ?string
    {
        try {
            return Devalue::stringify(Devalue::parse($text, Vector::revivers()), Vector::reducers());
        } catch (ParseException) {
            return null;
        }
    }

    public function testPhpRewritesJavaScriptOutputByteForByte(): void
    {
        $fixtures = self::runJs('', ['fixtures', (string) self::cases(), (string) self::start()]);
        $texts = array_column($fixtures, 'text');
        $expected = self::runJs(json_encode($texts, JSON_THROW_ON_ERROR), ['roundtrip']);
        $failures = [];
        foreach ($fixtures as $i => $fixture) {
            $got = self::rewrite($fixture['text']);
            if ($got !== $expected[$i]) {
                $failures[] = [$fixture['name'], $fixture['text'], $expected[$i], $got];
            }
        }
        self::assertSame([], array_slice($failures, 0, 3), count($failures) . ' of ' . count($fixtures) . ' cases differ');
    }

    public function testHandpickedValuesReadAsExpected(): void
    {
        $byName = array_column(self::runJs('', ['fixtures', '0']), 'text', 'name');

        $date = Devalue::parse($byName['date']);
        self::assertInstanceOf(\DateTimeImmutable::class, $date);
        self::assertSame('2026-12-20 06:30:15.123000 +00:00', $date->format('Y-m-d H:i:s.u P'));
        self::assertEquals(new JsDate(''), Devalue::parse($byName['invalid-date']));

        $cyclic = Devalue::parse($byName['cycle']);
        self::assertSame($cyclic, $cyclic->self);

        self::assertSame([1, Js::Hole, 3, Js::Hole], Devalue::parse($byName['holes']));

        $sparse = Devalue::parse($byName['sparse']);
        self::assertInstanceOf(SparseArray::class, $sparse);
        self::assertSame(1000001, $sparse->length);
        self::assertSame('far', $sparse[1000000]);

        $typed = Devalue::parse($byName['typed']);
        self::assertSame($typed[0]->buffer, $typed[1]->buffer);
        self::assertSame(2, $typed[0]->byteOffset);

        $vectors = Devalue::parse($byName['vector'], Vector::revivers());
        self::assertEquals(new Vector(1, 2), $vectors[0]);

        self::assertSame(Js::Undefined, Devalue::parse($byName['undefined-root']));
        self::assertSame('hi', Devalue::parse($byName['string-root']));
        self::assertSame(-0.0, Devalue::parse($byName['negative-zero-root']));

        $bigints = Devalue::parse($byName['bigints']);
        self::assertEquals([new BigInt(1), new BigInt('-123456789012345678901234567890')], $bigints);

        $shared = Devalue::parse($byName['shared']);
        self::assertSame($shared[0], $shared[1]->y);
        self::assertSame($shared[0], $shared[2]);

        $root = Devalue::parse($byName['root-cycle']);
        self::assertSame(Devalue::stringify($root), $byName['root-cycle']);
    }

    private function pick(array $list): mixed
    {
        return $list[mt_rand(0, count($list) - 1)];
    }

    private function chance(float $p): bool
    {
        return mt_rand() / mt_getrandmax() < $p;
    }

    /** @param list<mixed> $pool */
    private function randomValue(int $depth, array &$pool): mixed
    {
        if ($pool !== [] && $this->chance(0.08)) {
            return $this->pick($pool);
        }
        if ($depth <= 0 || $this->chance(0.45)) {
            return match (mt_rand(0, 14)) {
                0 => mt_rand(-1000, 999),
                1 => (mt_rand() / mt_getrandmax() - 0.5) * 10 ** mt_rand(-20, 19),
                2 => $this->pick([NAN, INF, -INF, -0.0, 0.0, 9007199254740991, 1e21, 5e-324, PHP_INT_MAX]),
                3 => $this->pick(self::STRINGS),
                4 => Js::Undefined,
                5 => null,
                6 => $this->chance(0.5),
                7 => $this->pick([new BigInt(mt_rand(0, 999999)), new BigInt('18446744073709551716'), new BigInt('-1180591620717411303424')]),
                8 => (new \DateTimeImmutable('@' . mt_rand(-30000000000, 250000000000)))->modify('+' . mt_rand(0, 999) . ' milliseconds'),
                9 => $this->pick([new JsRegExp('a.b', 'g'), new JsRegExp('x/y', 'i'), new JsRegExp(''), new JsRegExp('[/]', 'msu')]),
                10 => $this->pick([new Url('https://example.com/a%20b?x=1#f'), new UrlSearchParams('a=1&b=2'), new JsDate('')]),
                11 => (function (): mixed {
                    $buffer = new ArrayBuffer(implode('', array_map('chr', range(0, 15))));
                    return $this->pick([
                        TypedArray::of('Float64Array', [0.1, NAN]),
                        TypedArray::of('BigInt64Array', [new BigInt(-5), new BigInt('9223372036854775807')]),
                        TypedArray::of('Int16Array', [-2, 300]),
                        new TypedArray('Uint8Array', $buffer, 4, 4),
                        new TypedArray('DataView', $buffer, 2, 6),
                        $buffer,
                    ]);
                })(),
                12 => new Boxed($this->pick([5, 's', true, new BigInt(7), NAN, -0.0])),
                13 => new Vector(mt_rand(0, 9), $this->pick(self::STRINGS)),
                default => $this->pick(self::KEYS),
            };
        }
        switch (mt_rand(0, 6)) {
            case 0:
                $list = [];
                $n = mt_rand(0, 4);
                for ($i = 0; $i < $n; $i++) {
                    $list[] = $this->chance(0.8) ? $this->randomValue($depth - 1, $pool) : Js::Hole;
                }
                return $list;
            case 1:
                $sparse = new SparseArray(mt_rand(1, 59));
                $pool[] = $sparse;
                $sparse[mt_rand(0, $sparse->length - 1)] = $this->randomValue($depth - 1, $pool);
                return $sparse;
            case 2:
            case 3:
                $obj = $this->chance(0.15) ? new NullObject() : new \stdClass();
                $pool[] = $obj;
                $n = mt_rand(0, 3);
                for ($i = 0; $i < $n; $i++) {
                    $obj->{$this->pick(self::KEYS)} = $this->randomValue($depth - 1, $pool);
                }
                return $obj;
            case 4:
                $set = new JsSet();
                $pool[] = $set;
                $n = mt_rand(0, 3);
                for ($i = 0; $i < $n; $i++) {
                    $set->add($this->randomValue($depth - 1, $pool));
                }
                return $set;
            case 5:
                $map = new JsMap();
                $pool[] = $map;
                $n = mt_rand(0, 2);
                for ($i = 0; $i < $n; $i++) {
                    $map->set($this->randomValue($depth - 1, $pool), $this->randomValue($depth - 1, $pool));
                }
                return $map;
            default:
                $assoc = [];
                $n = mt_rand(1, 3);
                for ($i = 0; $i < $n; $i++) {
                    $assoc[$this->pick(['name', 'x.y', 'é', '$id', '<'])] = $this->randomValue($depth - 1, $pool);
                }
                return $assoc;
        }
    }

    public function testJavaScriptReadsPhpOutput(): void
    {
        $texts = [];
        for ($i = self::start(); $i < self::start() + self::cases(); $i++) {
            mt_srand($i + 1);
            $pool = [];
            $texts[] = Devalue::stringify($this->randomValue(4, $pool), Vector::reducers());
        }
        $js = self::runJs(json_encode($texts, JSON_THROW_ON_ERROR), ['roundtrip']);
        $unchanged = 0;
        $failures = [];
        $texts = array_values($texts);
        foreach ($texts as $i => $text) {
            $ours = self::rewrite($text);
            if ($js[$i] === $text) {
                $unchanged++;
            }
            if ($js[$i] === null || $js[$i] !== $ours) {
                $failures[] = [$text, $js[$i], $ours];
            }
        }
        self::assertSame([], array_slice($failures, 0, 3), count($failures) . ' of ' . count($texts) . ' cases differ');
        self::assertGreaterThanOrEqual((int) (count($texts) * 0.95), $unchanged);
    }
}
