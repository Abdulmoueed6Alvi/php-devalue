<?php

declare(strict_types=1);

namespace Devalue;

/** A JavaScript URLSearchParams object, kept as its query string ("a=1&b=2"). */
final class UrlSearchParams implements \Stringable
{
    public function __construct(public readonly string $query)
    {
    }

    /**
     * The parameters as name/value pairs, in order (a name can repeat).
     *
     * @return list<array{string, string}>
     */
    public function pairs(): array
    {
        $out = [];
        foreach (explode('&', $this->query) as $part) {
            if ($part === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            $out[] = [urldecode($name), urldecode($value)];
        }
        return $out;
    }

    public function __toString(): string
    {
        return $this->query;
    }
}
