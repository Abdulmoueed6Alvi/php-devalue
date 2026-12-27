<?php

declare(strict_types=1);

namespace Devalue;

/**
 * A JavaScript regular expression: its source and flags, normalized the way
 * new RegExp(source, flags) normalizes them ("" becomes "(?:)", a bare "/"
 * becomes "\/", flags in JavaScript's order).
 */
final class JsRegExp implements \Stringable
{
    private const FLAG_ORDER = 'dgimsuvy';

    public readonly string $source;
    public readonly string $flags;

    /** @throws \InvalidArgumentException for flags JavaScript rejects */
    public function __construct(string $source, string $flags = '')
    {
        $this->source = self::escapeSource($source);
        $this->flags = self::normalizeFlags($flags);
    }

    /**
     * Reads a PCRE pattern with delimiters, such as "/a.b/i" or "#x/y#s". The
     * flags i, m, s and u carry over; the syntax is not translated.
     */
    public static function fromPcre(string $pattern): self
    {
        $delimiter = $pattern[0] ?? '/';
        $end = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'][$delimiter] ?? $delimiter;
        $last = strrpos($pattern, $end);
        if ($last === false || $last === 0) {
            throw new \InvalidArgumentException("not a delimited pattern: $pattern");
        }
        $source = substr($pattern, 1, $last - 1);
        if ($delimiter !== '/') {
            $source = str_replace('\\' . $delimiter, $delimiter, $source);
        }
        $flags = count_chars(preg_replace('/[^imsu]/', '', substr($pattern, $last + 1)) ?? '', 3);
        return new self($source, $flags);
    }

    /** The regexp as a PCRE pattern for preg_match() (best effort: i, m, s and u carry over). */
    public function toPcre(): string
    {
        $modifiers = '';
        foreach (['i', 'm', 's', 'u'] as $flag) {
            if (str_contains($this->flags, $flag)) {
                $modifiers .= $flag;
            }
        }
        return '/' . ($this->source === '(?:)' ? '' : $this->source) . '/' . $modifiers;
    }

    public function __toString(): string
    {
        return '/' . $this->source . '/' . $this->flags;
    }

    private static function normalizeFlags(string $flags): string
    {
        $seen = [];
        $len = strlen($flags);
        for ($i = 0; $i < $len; $i++) {
            $f = $flags[$i];
            if (!str_contains(self::FLAG_ORDER, $f) || isset($seen[$f])) {
                throw new \InvalidArgumentException("Invalid flags supplied to RegExp constructor '$flags'");
            }
            $seen[$f] = true;
        }
        if (isset($seen['u'], $seen['v'])) {
            throw new \InvalidArgumentException("Invalid flags supplied to RegExp constructor '$flags'");
        }
        $out = '';
        foreach (str_split(self::FLAG_ORDER) as $f) {
            if (isset($seen[$f])) {
                $out .= $f;
            }
        }
        return $out;
    }

    /** As RegExp.prototype.source writes the pattern: slashes outside classes and line breaks escaped. */
    private static function escapeSource(string $source): string
    {
        if ($source === '') {
            return '(?:)';
        }
        $out = '';
        $escaped = false;
        $inClass = false;
        $len = strlen($source);
        for ($i = 0; $i < $len; $i++) {
            $ch = $source[$i];
            if ($escaped) {
                $escaped = false;
                $out .= match ($ch) {
                    "\n" => 'n',
                    "\r" => 'r',
                    default => $ch,
                };
                continue;
            }
            if ($ch === '\\') {
                $escaped = true;
            } elseif ($ch === '[') {
                $inClass = true;
            } elseif ($ch === ']') {
                $inClass = false;
            } elseif ($ch === '/' && !$inClass) {
                $out .= '\\';
            } elseif ($ch === "\n") {
                $out .= '\\n';
                continue;
            } elseif ($ch === "\r") {
                $out .= '\\r';
                continue;
            } elseif (substr($source, $i, 3) === "\u{2028}" || substr($source, $i, 3) === "\u{2029}") {
                $out .= substr($source, $i, 3) === "\u{2028}" ? '\\u2028' : '\\u2029';
                $i += 2;
                continue;
            }
            $out .= $ch;
        }
        return $out;
    }
}
