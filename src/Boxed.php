<?php

declare(strict_types=1);

namespace Devalue;

/** A boxed primitive, such as JavaScript's new Number(5), new String("s") or Object(1n). */
final class Boxed
{
    public readonly int|float|string|bool|BigInt $value;

    public function __construct(int|float|string|bool|BigInt $value)
    {
        $this->value = $value;
    }
}
