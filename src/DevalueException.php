<?php

declare(strict_types=1);

namespace Devalue;

/**
 * Thrown by Devalue::stringify() for a value devalue cannot write.
 *
 * $path says where the value sits (such as ".users[0].avatar"), $value is
 * the value itself and $root the value passed to stringify(), as in
 * devalue's DevalueError.
 */
final class DevalueException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $path,
        public readonly mixed $value,
        public readonly mixed $root,
    ) {
        parent::__construct($message);
    }
}
