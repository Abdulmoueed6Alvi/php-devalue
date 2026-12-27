<?php

declare(strict_types=1);

namespace Devalue;

/** A Temporal value (Temporal.PlainDate and so on), kept as its kind and text. */
final class Temporal implements \Stringable
{
    public const KINDS = ['Temporal.Duration', 'Temporal.Instant', 'Temporal.PlainDate', 'Temporal.PlainTime',
        'Temporal.PlainDateTime', 'Temporal.PlainMonthDay', 'Temporal.PlainYearMonth', 'Temporal.ZonedDateTime'];

    public function __construct(public readonly string $kind, public readonly string $text)
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("unknown Temporal kind: \"$kind\"");
        }
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
