<?php

namespace App\Support\Machines;

/**
 * A machine's name is shown everywhere and also names its folder of
 * backups, so it goes to machines as part of a path. It is one line of
 * text: no line breaks, tabs or other control characters, saved or sent.
 */
final class MachineName
{
    /** Line breaks, control and invisible formatting characters. */
    private const string NOT_TEXT = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u';

    public const string MESSAGE = 'A name is one line of text, with no line breaks or control characters.';

    public static function valid(mixed $name): bool
    {
        return is_string($name) && mb_check_encoding($name, 'UTF-8') && preg_match(self::NOT_TEXT, $name) === 0;
    }

    /** The name as one line: each run of those characters becomes a space. */
    public static function clean(mixed $name): string
    {
        $name = is_scalar($name) ? (string) $name : '';
        if (! mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        }
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $name);

        return trim((string) preg_replace('/ {2,}/', ' ', $name));
    }

    /**
     * A validation rule for a name someone types.
     *
     * @return \Closure(string, mixed, \Closure(string): void): void
     */
    public static function rule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if (! self::valid($value)) {
                $fail(self::MESSAGE);
            }
        };
    }
}
