<?php

declare(strict_types=1);

namespace Devalue\Tests;

/** The custom type the cross-language tests send both ways. */
final class Vector
{
    public function __construct(public mixed $x, public mixed $y)
    {
    }

    /** @return array<string, callable> */
    public static function reducers(): array
    {
        // Returning references keeps a shared array shared (see README, "Custom types").
        return ['Vector' => static fn (mixed $v): array|false => $v instanceof self ? [&$v->x, &$v->y] : false];
    }

    /** @return array<string, callable> */
    public static function revivers(): array
    {
        // Assigning by reference keeps a shared array shared (see README, "Custom types").
        return ['Vector' => static function (array $xy): self {
            $vector = new self(null, null);
            $vector->x = &$xy[0];
            $vector->y = &$xy[1];
            return $vector;
        }];
    }
}
