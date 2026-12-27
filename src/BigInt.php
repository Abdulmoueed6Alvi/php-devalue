<?php

declare(strict_types=1);

namespace Devalue;

/**
 * A JavaScript bigint, kept as its decimal digits so any size works without
 * ext-gmp or ext-bcmath.
 *
 * Bigints read from a payload come back as BigInt. When writing, plain PHP
 * integers beyond JavaScript's safe range (±(2**53 - 1)) are sent as bigints
 * too, since a JavaScript number cannot hold them exactly.
 */
final class BigInt implements \Stringable, \JsonSerializable
{
    /** The value in decimal, such as "-123". */
    public readonly string $value;

    public function __construct(int|string $value)
    {
        if (is_int($value)) {
            $this->value = (string) $value;
            return;
        }
        if (preg_match('/^([+-]?)0*(\d+)$/D', $value, $m) !== 1) {
            throw new \InvalidArgumentException("not a whole number: \"$value\"");
        }
        $digits = $m[2];
        $this->value = ($m[1] === '-' && $digits !== '0') ? '-' . $digits : $digits;
    }

    public static function of(int|string $value): self
    {
        return new self($value);
    }

    /**
     * BigInt(value) as JavaScript reads it: decimal text with optional sign
     * and surrounding whitespace, 0x / 0o / 0b literals, "" (0), whole
     * numbers and booleans.
     *
     * @throws ParseException when JavaScript would throw
     */
    public static function fromJs(mixed $value): self
    {
        if (is_bool($value)) {
            return new self($value ? 1 : 0);
        }
        if (is_int($value)) {
            return new self($value);
        }
        if (is_float($value)) {
            if (is_finite($value) && floor($value) === $value) {
                return new self(Internal\Json::integerDigits($value));
            }
            throw new ParseException('The number ' . Internal\Json::number($value)
                . ' cannot be converted to a BigInt because it is not an integer');
        }
        if (is_string($value)) {
            $text = Internal\Json::trimJs($value);
            if ($text === '') {
                return new self(0);
            }
            if (preg_match('/^[+-]?\d+$/D', $text) === 1) {
                return new self($text);
            }
            if (preg_match('/^0([xXoObB])([0-9a-fA-F]+)$/D', $text, $m) === 1) {
                $base = ['x' => 16, 'o' => 8, 'b' => 2][strtolower($m[1])];
                $digits = strtolower($m[2]);
                $allowed = substr('0123456789abcdef', 0, $base);
                if (strspn($digits, $allowed) === strlen($digits)) {
                    return new self(self::toDecimal($digits, $base));
                }
            }
        }
        $shown = is_string($value) ? $value : get_debug_type($value);
        throw new ParseException("Cannot convert $shown to a BigInt");
    }

    /** Whether the value fits in a PHP int. */
    public function fitsInt(): bool
    {
        $abs = ltrim($this->value, '-');
        $limit = $this->value[0] === '-' ? '9223372036854775808' : '9223372036854775807';
        return strlen($abs) < strlen($limit) || (strlen($abs) === strlen($limit) && $abs <= $limit);
    }

    /** @throws \OverflowException when the value does not fit in a PHP int */
    public function toInt(): int
    {
        if (!$this->fitsInt()) {
            throw new \OverflowException("{$this->value} does not fit in a PHP int");
        }
        return $this->value === '-9223372036854775808' ? PHP_INT_MIN : (int) $this->value;
    }

    public function equals(self|int|string $other): bool
    {
        $other = $other instanceof self ? $other : new self($other);
        return $other->value === $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /** JSON has no bigints, so this writes the digits as a string, as most APIs do. */
    public function jsonSerialize(): string
    {
        return $this->value;
    }

    private static function toDecimal(string $digits, int $base): string
    {
        $decimal = [0]; // little-endian base-10**9 limbs
        $len = strlen($digits);
        for ($i = 0; $i < $len; $i++) {
            $carry = (int) hexdec($digits[$i]);
            foreach ($decimal as $j => $limb) {
                $v = $limb * $base + $carry;
                $decimal[$j] = $v % 1000000000;
                $carry = intdiv($v, 1000000000);
            }
            while ($carry > 0) {
                $decimal[] = $carry % 1000000000;
                $carry = intdiv($carry, 1000000000);
            }
        }
        $out = (string) array_pop($decimal);
        while ($decimal !== []) {
            $out .= str_pad((string) array_pop($decimal), 9, '0', STR_PAD_LEFT);
        }
        return $out;
    }
}
