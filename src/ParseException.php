<?php

declare(strict_types=1);

namespace Devalue;

/**
 * Thrown by Devalue::parse() and Devalue::unflatten() for text or data that
 * devalue would refuse. The messages are devalue's own ("Invalid input",
 * "Unknown type Foo", ...).
 */
final class ParseException extends \InvalidArgumentException
{
}
