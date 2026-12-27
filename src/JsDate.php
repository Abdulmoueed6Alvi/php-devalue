<?php

declare(strict_types=1);

namespace Devalue;

/**
 * A JavaScript Date that PHP's DateTimeImmutable should not stand for: an
 * invalid date (text "") or a date text this library cannot read exactly,
 * such as one in local time. It keeps the text as sent and writes it back
 * unchanged.
 */
final class JsDate implements \Stringable
{
    public function __construct(public readonly string $text = '')
    {
    }

    public function isValid(): bool
    {
        return $this->text !== '';
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
