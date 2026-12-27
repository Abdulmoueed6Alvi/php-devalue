<?php

declare(strict_types=1);

namespace Devalue\Internal;

/**
 * @internal
 *
 * JSON text as JavaScript sees it: reading as JSON.parse does, strings and
 * numbers written as JSON.stringify and devalue write them.
 */
final class Json
{
    public const MAX_SAFE_INTEGER = 9007199254740991;

    private const ESCAPES = ['"' => '\\"', '\\' => '\\\\', "\x08" => '\\b', "\x0C" => '\\f', "\n" => '\\n',
        "\r" => '\\r', "\t" => '\\t'];

    private string $s;
    private int $pos = 0;
    private int $len;

    private function __construct(string $text)
    {
        $this->s = $text;
        $this->len = strlen($text);
    }

    /** A number as JavaScript's Number.prototype.toString writes it. */
    public static function number(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }
        if ($value == 0.0) {
            return '0';
        }
        $sign = $value < 0 ? '-' : '';
        [$digits, $n] = self::shortest(abs($value));
        $k = strlen($digits);
        if ($k <= $n && $n <= 21) {
            $body = $digits . str_repeat('0', $n - $k);
        } elseif ($n > 0 && $n <= 21) {
            $body = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif ($n > -6 && $n <= 0) {
            $body = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $eStr = $e < 0 ? '-' . (-$e) : '+' . $e;
            $body = $k === 1 ? $digits . 'e' . $eStr : $digits[0] . '.' . substr($digits, 1) . 'e' . $eStr;
        }
        return $sign . $body;
    }

    /** The decimal digits of a whole float, such as 1e21 -> "1000000000000000000000". */
    public static function integerDigits(float $value): string
    {
        $sign = $value < 0 ? '-' : '';
        $value = abs($value);
        if ($value < 1e15) {
            return $sign . (string) (int) $value;
        }
        // exact: a double at or above 2**53 is a whole number times a power of two
        $exp = 0;
        while ($value >= 9007199254740992.0) {
            $value /= 2;
            $exp++;
        }
        $digits = (string) (int) $value;
        for ($i = 0; $i < $exp; $i++) {
            $digits = self::double($digits);
        }
        return $sign . $digits;
    }

    private static function double(string $digits): string
    {
        $out = '';
        $carry = 0;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i] * 2 + $carry;
            $out = ($d % 10) . $out;
            $carry = intdiv($d, 10);
        }
        return $carry ? $carry . $out : $out;
    }

    /** @return array{string, int} shortest round-trip digits and the decimal point position */
    private static function shortest(float $abs): array
    {
        $repr = '';
        for ($p = 1; $p <= 17; $p++) {
            $repr = sprintf('%.' . ($p - 1) . 'e', $abs);
            if ((float) $repr === $abs) {
                break;
            }
        }
        [$mantissa, $exp] = explode('e', $repr);
        $digits = rtrim(str_replace('.', '', $mantissa), '0');
        return [$digits === '' ? '0' : $digits, (int) $exp + 1];
    }

    /** JavaScript's String.prototype.trim(): whitespace and line terminators. */
    public static function trimJs(string $s): string
    {
        return preg_replace('/^[\s\x{FEFF}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+|'
            . '[\s\x{FEFF}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+$/u', '', $s) ?? $s;
    }

    /** A string as devalue quotes it: JSON, plus <, U+2028 and U+2029 escaped (safe in a <script> tag). */
    public static function quote(string $str): string
    {
        if (preg_match('/^[^"<\\\\\x00-\x1f\x80-\xff]*$/D', $str) === 1) {
            return '"' . $str . '"';
        }
        return str_replace(['<', "\u{2028}", "\u{2029}"], ['\\u003C', '\\u2028', '\\u2029'], self::quoteJson($str));
    }

    /** A string as JSON.stringify writes it; lone surrogates (WTF-8) become \udxxx. */
    public static function quoteJson(string $str): string
    {
        $out = '"';
        if (mb_check_encoding($str, 'UTF-8')) {
            $out .= self::escape($str);
        } else {
            $run = '';
            $n = strlen($str);
            $i = 0;
            while ($i < $n) {
                $b = ord($str[$i]);
                if ($b === 0xED && $i + 2 < $n && ord($str[$i + 1]) >= 0xA0 && ord($str[$i + 1]) <= 0xBF) {
                    $code = 0xD000 | ((ord($str[$i + 1]) & 0x3F) << 6) | (ord($str[$i + 2]) & 0x3F);
                    $out .= self::escape(mb_scrub($run, 'UTF-8')) . sprintf('\\u%04x', $code);
                    $run = '';
                    $i += 3;
                } else {
                    $run .= $str[$i];
                    $i++;
                }
            }
            $out .= self::escape(mb_scrub($run, 'UTF-8'));
        }
        return $out . '"';
    }

    private static function escape(string $s): string
    {
        return preg_replace_callback(
            '/["\\\\\x00-\x1f]/',
            static fn (array $m): string => self::ESCAPES[$m[0]] ?? sprintf('\\u%04x', ord($m[0])),
            $s
        ) ?? $s;
    }

    /** Whether a key is an array index, which JavaScript lists first in an object. */
    public static function isIndexKey(string $key): bool
    {
        return preg_match('/^(?:0|[1-9]\d{0,9})$/D', $key) === 1 && (int) $key <= 4294967294;
    }

    /**
     * Keys in JavaScript's property order: array indices ascending, then the
     * rest in insertion order.
     *
     * @param array<int|string> $keys
     * @return list<string>
     */
    public static function order(array $keys): array
    {
        $indices = [];
        $rest = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            if (self::isIndexKey($key)) {
                $indices[] = $key;
            } else {
                $rest[] = $key;
            }
        }
        if ($indices === []) {
            return $rest;
        }
        usort($indices, static fn (string $a, string $b): int => (int) $a <=> (int) $b);
        return array_merge($indices, $rest);
    }

    /** UTF-8 for a code point; lone surrogates become their three WTF-8 bytes. */
    public static function utf8(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F)) . chr(0x80 | (($cp >> 6) & 0x3F))
            . chr(0x80 | ($cp & 0x3F));
    }

    // --- reading -----------------------------------------------------------------

    /**
     * Reads JSON the way JSON.parse does: objects become \stdClass, arrays
     * lists, integers JavaScript cannot hold exactly become floats, and lone
     * UTF-16 surrogates survive (as WTF-8).
     *
     * @throws \JsonException on invalid JSON
     */
    public static function decode(string $text): mixed
    {
        $p = new self($text);
        $p->skipWs();
        $value = $p->readValue(0);
        $p->skipWs();
        if ($p->pos < $p->len) {
            $p->fail('unexpected data after the value');
        }
        return $value;
    }

    private function fail(string $message): never
    {
        throw new \JsonException("invalid JSON at offset {$this->pos}: $message");
    }

    private function skipWs(): void
    {
        $this->pos += strspn($this->s, " \t\n\r", $this->pos);
    }

    private function readValue(int $depth): mixed
    {
        if ($depth > 10000) {
            $this->fail('nested too deeply');
        }
        $c = $this->pos < $this->len ? $this->s[$this->pos] : '';
        return match (true) {
            $c === '{' => $this->readObject($depth),
            $c === '[' => $this->readArray($depth),
            $c === '"' => $this->readString(),
            $c === 't' => $this->literal('true', true),
            $c === 'f' => $this->literal('false', false),
            $c === 'n' => $this->literal('null', null),
            $c === '-' || ($c >= '0' && $c <= '9' && $c !== '') => $this->readNumber(),
            default => $this->fail('unexpected character'),
        };
    }

    private function literal(string $word, mixed $value): mixed
    {
        if (substr($this->s, $this->pos, strlen($word)) !== $word) {
            $this->fail('invalid literal');
        }
        $this->pos += strlen($word);
        return $value;
    }

    private function readNumber(): int|float
    {
        if (preg_match('/\G-?(?:0|[1-9]\d*)(\.\d+)?([eE][+-]?\d+)?/', $this->s, $m, 0, $this->pos) !== 1) {
            $this->fail('invalid number');
        }
        $this->pos += strlen($m[0]);
        if ($m[0] === '-0') {
            return -0.0;
        }
        if (!isset($m[1]) || ($m[1] === '' && !isset($m[2]))) {
            $digits = ltrim($m[0], '-');
            if (strlen($digits) < 16 || (strlen($digits) === 16 && $digits <= '9007199254740991')) {
                return (int) $m[0];
            }
            return (float) $m[0];
        }
        return (float) $m[0];
    }

    private function readObject(int $depth): \stdClass
    {
        $this->pos++;
        $obj = [];
        $this->skipWs();
        if ($this->pos < $this->len && $this->s[$this->pos] === '}') {
            $this->pos++;
            return new \stdClass();
        }
        while (true) {
            $this->skipWs();
            if ($this->pos >= $this->len || $this->s[$this->pos] !== '"') {
                $this->fail('expected a string key');
            }
            $key = $this->readString();
            $this->skipWs();
            if ($this->pos >= $this->len || $this->s[$this->pos] !== ':') {
                $this->fail("expected ':'");
            }
            $this->pos++;
            $this->skipWs();
            $obj[$key] = $this->readValue($depth + 1);
            $this->skipWs();
            $c = $this->pos < $this->len ? $this->s[$this->pos] : '';
            $this->pos++;
            if ($c === ',') {
                continue;
            }
            if ($c === '}') {
                return (object) $obj;
            }
            $this->pos--;
            $this->fail("expected ',' or '}'");
        }
    }

    /** @return list<mixed> */
    private function readArray(int $depth): array
    {
        $this->pos++;
        $arr = [];
        $this->skipWs();
        if ($this->pos < $this->len && $this->s[$this->pos] === ']') {
            $this->pos++;
            return $arr;
        }
        while (true) {
            $this->skipWs();
            $arr[] = $this->readValue($depth + 1);
            $this->skipWs();
            $c = $this->pos < $this->len ? $this->s[$this->pos] : '';
            $this->pos++;
            if ($c === ',') {
                continue;
            }
            if ($c === ']') {
                return $arr;
            }
            $this->pos--;
            $this->fail("expected ',' or ']'");
        }
    }

    private function readString(): string
    {
        $this->pos++;
        $out = '';
        while (true) {
            $plain = strcspn($this->s, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
                . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F", $this->pos);
            if ($plain > 0) {
                $out .= substr($this->s, $this->pos, $plain);
                $this->pos += $plain;
            }
            if ($this->pos >= $this->len) {
                $this->fail('unterminated string');
            }
            $c = $this->s[$this->pos++];
            if ($c === '"') {
                return $out;
            }
            if ($c !== '\\') {
                $this->pos--;
                $this->fail('control character in string');
            }
            $e = $this->pos < $this->len ? $this->s[$this->pos++] : '';
            switch ($e) {
                case '"':
                case '\\':
                case '/':
                    $out .= $e;
                    break;
                case 'b':
                    $out .= "\x08";
                    break;
                case 'f':
                    $out .= "\x0C";
                    break;
                case 'n':
                    $out .= "\n";
                    break;
                case 'r':
                    $out .= "\r";
                    break;
                case 't':
                    $out .= "\t";
                    break;
                case 'u':
                    $code = $this->hex4();
                    if ($code >= 0xD800 && $code <= 0xDBFF
                        && preg_match('/\G\\\\u[dD][c-fC-F]/', $this->s, $m, 0, $this->pos) === 1) {
                        $this->pos += 2;
                        $low = $this->hex4();
                        $out .= self::utf8(0x10000 + (($code - 0xD800) << 10) + ($low - 0xDC00));
                    } else {
                        $out .= self::utf8($code);
                    }
                    break;
                default:
                    $this->pos--;
                    $this->fail('invalid escape');
            }
        }
    }

    private function hex4(): int
    {
        $hex = substr($this->s, $this->pos, 4);
        if (strlen($hex) !== 4 || !ctype_xdigit($hex)) {
            $this->fail('invalid \\u escape');
        }
        $this->pos += 4;
        return (int) hexdec($hex);
    }
}
