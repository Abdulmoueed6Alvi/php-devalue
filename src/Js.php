<?php

declare(strict_types=1);

namespace Devalue;

/**
 * JavaScript values PHP has no word for.
 *
 * - Js::Undefined is JavaScript's undefined (null stands for null).
 * - Js::Hole is an empty slot in an array, as in [1, , 3].
 */
enum Js
{
    case Undefined;
    case Hole;
}
