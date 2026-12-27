<?php

declare(strict_types=1);

namespace Devalue;

/**
 * A typed array (Uint8Array, Float64Array, ...) or DataView: a view of
 * $length elements of an ArrayBuffer, starting at $byteOffset. Two views of
 * one buffer still share it after a round trip.
 *
 * TypedArray::of('Float32Array', [1.5, 2]) makes one with its own buffer;
 * toArray() reads the numbers (little-endian, as JavaScript does on every
 * common machine), bytes() the bytes it covers.
 */
final class TypedArray
{
    /** kind => [bytes per element, pack() code] */
    public const KINDS = [
        'Int8Array' => [1, 'c'], 'Uint8Array' => [1, 'C'], 'Uint8ClampedArray' => [1, 'C'],
        'Int16Array' => [2, 'v'], 'Uint16Array' => [2, 'v'], 'Float16Array' => [2, 'v'],
        'Int32Array' => [4, 'V'], 'Uint32Array' => [4, 'V'], 'Float32Array' => [4, 'g'],
        'Float64Array' => [8, 'e'], 'BigInt64Array' => [8, 'P'], 'BigUint64Array' => [8, 'P'],
        'DataView' => [1, 'C'],
    ];

    public readonly int $length;

    /**
     * Like new Float64Array(buffer, byteOffset, length). For a DataView the
     * length is in bytes.
     *
     * @throws \InvalidArgumentException as JavaScript throws a RangeError
     */
    public function __construct(
        public readonly string $kind,
        public readonly ArrayBuffer $buffer,
        public readonly int $byteOffset = 0,
        ?int $length = null,
    ) {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException("unknown typed array kind: \"$kind\"");
        }
        $size = self::KINDS[$kind][0];
        if ($byteOffset < 0 || $byteOffset % $size !== 0) {
            throw new \InvalidArgumentException("start offset of $kind should be a multiple of $size");
        }
        $total = $buffer->byteLength();
        if ($length === null) {
            $rest = $total - $byteOffset;
            if ($rest < 0 || $rest % $size !== 0) {
                throw new \InvalidArgumentException("byte length of $kind should be a multiple of $size");
            }
            $length = intdiv($rest, $size);
        }
        if ($length < 0 || $byteOffset + $length * $size > $total) {
            throw new \InvalidArgumentException("Invalid typed array length: $length");
        }
        $this->length = $length;
    }

    /** @param iterable<int|float|string|BigInt> $values */
    public static function of(string $kind, iterable $values): self
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \InvalidArgumentException("unknown typed array kind: \"$kind\"");
        }
        [$size, $code] = self::KINDS[$kind];
        $bytes = '';
        foreach ($values as $value) {
            $bytes .= match ($kind) {
                'Float16Array' => pack('v', self::toHalf((float) $value)),
                'Float32Array', 'Float64Array' => pack($code, (float) $value),
                'BigInt64Array', 'BigUint64Array' => self::packBig($value, $kind === 'BigUint64Array'),
                'Uint8ClampedArray' => pack('C', max(0, min(255, (int) round((float) $value)))),
                'Int16Array', 'Uint16Array' => pack('v', (int) $value & 0xFFFF),
                'Int32Array', 'Uint32Array' => pack('V', (int) $value & 0xFFFFFFFF),
                default => pack($code, (int) $value),
            };
        }
        return new self($kind, new ArrayBuffer($bytes));
    }

    public function byteLength(): int
    {
        return $this->length * self::KINDS[$this->kind][0];
    }

    public function bytes(): string
    {
        return substr($this->buffer->bytes, $this->byteOffset, $this->byteLength());
    }

    /**
     * The elements as PHP numbers (BigInt for the bigint kinds; bytes for a DataView).
     *
     * @return list<int|float|BigInt>
     */
    public function toArray(): array
    {
        $bytes = $this->bytes();
        if ($bytes === '') {
            return [];
        }
        [, $code] = self::KINDS[$this->kind];
        $values = array_values(unpack($code . '*', $bytes) ?: []);
        return match ($this->kind) {
            'Float16Array' => array_map(self::fromHalf(...), $values),
            'Int16Array' => array_map(static fn (int $v): int => $v >= 0x8000 ? $v - 0x10000 : $v, $values),
            'Int32Array' => array_map(static fn (int $v): int => $v >= 0x80000000 ? $v - 0x100000000 : $v, $values),
            'BigInt64Array' => array_map(static fn (int $v): BigInt => new BigInt($v), $values),
            'BigUint64Array' => array_map(static fn (int $v): BigInt => new BigInt(
                $v >= 0 ? (string) $v : self::addUnsigned((string) $v)
            ), $values),
            default => $values,
        };
    }

    private static function addUnsigned(string $negative): string
    {
        // $negative + 2**64, digit by digit
        $a = '18446744073709551616';
        $b = str_pad(ltrim($negative, '-'), strlen($a), '0', STR_PAD_LEFT);
        $out = '';
        $borrow = 0;
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $d = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $out = ($d + 10 * $borrow) . $out;
        }
        return ltrim($out, '0') ?: '0';
    }

    private static function packBig(int|float|string|BigInt $value, bool $unsigned): string
    {
        $digits = $value instanceof BigInt ? $value->value : (new BigInt(is_float($value) ? (int) $value : $value))->value;
        if ($unsigned && $digits[0] !== '-' && !(new BigInt($digits))->fitsInt()) {
            // 2**63 .. 2**64-1: subtract 2**64 to get the same bits as a signed int
            $digits = '-' . self::subtractFrom('18446744073709551616', $digits);
        }
        return pack('P', (new BigInt($digits))->toInt());
    }

    private static function subtractFrom(string $a, string $b): string
    {
        $b = str_pad($b, strlen($a), '0', STR_PAD_LEFT);
        $out = '';
        $borrow = 0;
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $d = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            $out = ($d + 10 * $borrow) . $out;
        }
        return ltrim($out, '0') ?: '0';
    }

    private static function fromHalf(int $bits): float
    {
        $sign = ($bits & 0x8000) ? -1.0 : 1.0;
        $exp = ($bits >> 10) & 0x1F;
        $frac = $bits & 0x3FF;
        if ($exp === 0) {
            return $sign * $frac * 2 ** -24;
        }
        if ($exp === 31) {
            return $frac === 0 ? $sign * INF : NAN;
        }
        return $sign * (1 + $frac / 1024) * 2 ** ($exp - 15);
    }

    private static function toHalf(float $value): int
    {
        if (is_nan($value)) {
            return 0x7E00;
        }
        $sign = ($value < 0 || ($value == 0.0 && fdiv(1, $value) < 0)) ? 0x8000 : 0;
        $abs = abs($value);
        if ($abs >= 65520.0) {
            return $sign | 0x7C00;
        }
        if ($abs < 2 ** -14) {
            return $sign | self::roundEven($abs / 2 ** -24);
        }
        $exp = (int) floor(log($abs, 2));
        if (2 ** $exp > $abs) {
            $exp--;
        } elseif (2 ** ($exp + 1) <= $abs) {
            $exp++;
        }
        $mant = self::roundEven(($abs / 2 ** $exp - 1) * 1024);
        if ($mant === 1024) {
            $mant = 0;
            $exp++;
        }
        return $sign | (($exp + 15) << 10) | $mant;
    }

    private static function roundEven(float $x): int
    {
        $f = floor($x);
        $d = $x - $f;
        if ($d > 0.5 || ($d == 0.5 && fmod($f, 2.0) != 0.0)) {
            $f++;
        }
        return (int) $f;
    }
}
