<?php

declare(strict_types=1);

namespace Devalue\Internal;

use Devalue\JsDate;

/**
 * @internal
 *
 * Dates as JavaScript writes them (toISOString) and reads them (new Date(x)).
 */
final class Dates
{
    private const MAX_MS = 8640000000000000;

    /** Date.prototype.toISOString(): milliseconds, UTC, six-digit signed years outside 0..9999. */
    public static function toIso(\DateTimeInterface $date): string
    {
        $ms = $date->getTimestamp() * 1000 + intdiv((int) $date->format('u'), 1000);
        return self::isoFromMs($ms);
    }

    public static function isoFromMs(int $ms): string
    {
        $days = intdiv($ms, 86400000);
        $rest = $ms % 86400000;
        if ($rest < 0) {
            $rest += 86400000;
            $days--;
        }
        [$y, $m, $d] = self::civil($days);
        $year = $y >= 0 && $y <= 9999 ? sprintf('%04d', $y) : sprintf('%s%06d', $y < 0 ? '-' : '+', abs($y));
        return sprintf(
            '%s-%02d-%02dT%02d:%02d:%02d.%03dZ',
            $year,
            $m,
            $d,
            intdiv($rest, 3600000),
            intdiv($rest % 3600000, 60000),
            intdiv($rest % 60000, 1000),
            $rest % 1000
        );
    }

    /** new Date(value): a UTC DateTimeImmutable, or a JsDate when PHP should not stand for it. */
    public static function fromJs(mixed $value): \DateTimeImmutable|JsDate
    {
        if ($value === null || is_bool($value)) {
            return self::fromMs($value ? 1 : 0);
        }
        if (is_int($value) || is_float($value)) {
            if (is_float($value) && !is_finite($value)) {
                return new JsDate('');
            }
            return self::fromMs((int) (is_float($value) ? ($value < 0 ? ceil($value) : floor($value)) : $value));
        }
        if (!is_string($value)) {
            return new JsDate('');
        }
        $pattern = '/^([+-]\d{6}|\d{4})(?:-(\d\d)(?:-(\d\d))?)?'
            . '(?:T(\d\d):(\d\d)(?::(\d\d)(?:[.,](\d+))?)?(Z|[+-]\d\d:\d\d)?)?$/D';
        if (preg_match($pattern, $value, $m) !== 1 || $m[1] === '-000000') {
            return new JsDate($value === '' ? '' : $value);
        }
        $hasTime = isset($m[4]) && $m[4] !== '';
        $zone = $m[8] ?? '';
        if ($hasTime && $zone === '') {
            return new JsDate($value); // local time: depends on the reader's time zone
        }
        $year = (int) $m[1];
        $month = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 1;
        $day = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 1;
        $hour = $hasTime ? (int) $m[4] : 0;
        $min = $hasTime ? (int) $m[5] : 0;
        $sec = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
        $milli = isset($m[7]) && $m[7] !== '' ? (int) substr(str_pad($m[7], 3, '0'), 0, 3) : 0;
        $lastDay = [31, ($year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0)) ? 29 : 28, 31, 30, 31, 30,
            31, 31, 30, 31, 30, 31][$month - 1] ?? 0;
        $midnight = $hour === 24 && $min === 0 && $sec === 0 && $milli === 0;
        if ($month < 1 || $month > 12 || $day < 1 || $day > $lastDay || ($hour > 23 && !$midnight)
            || $min > 59 || $sec > 59) {
            return new JsDate('');
        }
        $offset = 0;
        if ($zone !== '' && $zone !== 'Z') {
            $oh = (int) substr($zone, 1, 2);
            $om = (int) substr($zone, 4, 2);
            if ($oh > 23 || $om > 59) {
                return new JsDate('');
            }
            $offset = ($zone[0] === '-' ? -1 : 1) * ($oh * 60 + $om) * 60000;
        }
        $ms = self::days($year, $month, $day) * 86400000 + (($hour * 60 + $min) * 60 + $sec) * 1000 + $milli - $offset;
        return self::fromMs($ms);
    }

    public static function fromMs(int $ms): \DateTimeImmutable|JsDate
    {
        if (abs($ms) > self::MAX_MS) {
            return new JsDate('');
        }
        $seconds = intdiv($ms, 1000);
        $milli = $ms % 1000;
        if ($milli < 0) {
            $milli += 1000;
            $seconds--;
        }
        $date = new \DateTimeImmutable('@' . $seconds);
        return $date->setTime(
            (int) $date->format('G'),
            (int) $date->format('i'),
            (int) $date->format('s'),
            $milli * 1000
        );
    }

    /** Days since 1970-01-01 for a proleptic Gregorian date (Howard Hinnant's algorithm). */
    private static function days(int $y, int $m, int $d): int
    {
        $y -= $m <= 2 ? 1 : 0;
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        return $era * 146097 + $doe - 719468;
    }

    /** @return array{int, int, int} */
    private static function civil(int $z): array
    {
        $z += 719468;
        $era = intdiv($z >= 0 ? $z : $z - 146096, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $y = $yoe + $era * 400;
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $d = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $m = $mp + ($mp < 10 ? 3 : -9);
        return [$y + ($m <= 2 ? 1 : 0), $m, $d];
    }
}
