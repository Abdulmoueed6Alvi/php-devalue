<?php

declare(strict_types=1);

namespace Devalue;

/**
 * An object made with Object.create(null). Use it like a \stdClass; devalue
 * writes it with its own tag so JavaScript gets a prototype-less object back.
 */
#[\AllowDynamicProperties]
class NullObject extends \stdClass
{
}
