<?php

declare(strict_types=1);

namespace Devalue;

/** A JavaScript ArrayBuffer: raw bytes that typed arrays can share. */
final class ArrayBuffer
{
    public function __construct(public string $bytes = '')
    {
    }

    public function byteLength(): int
    {
        return strlen($this->bytes);
    }
}
