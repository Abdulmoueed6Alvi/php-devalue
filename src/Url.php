<?php

declare(strict_types=1);

namespace Devalue;

/** A JavaScript URL object, kept as its text (the href). */
final class Url implements \Stringable
{
    public function __construct(public readonly string $href)
    {
    }

    public function __toString(): string
    {
        return $this->href;
    }
}
