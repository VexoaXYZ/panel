<?php

namespace App\Support\Console;

/**
 * A password handed to a command on its standard input, so it never shows
 * in the process list or the shell's history:
 *
 *   printf '%s' "$PASSWORD" | php artisan user:password sam@example.com
 */
final class PasswordInput
{
    // Far past the 128 characters a password may have, so too long a one is refused, not cut short.
    private const LIMIT = 4096;

    /** @param  resource|null  $stream */
    public function __construct(private $stream = null) {}

    /** Whether someone is at a terminal to be asked, with nothing piped in. */
    public function atTerminal(): bool
    {
        $stream = $this->stream();

        return $stream !== null && stream_isatty($stream);
    }

    /** What was piped in, without the line ending `echo` adds. */
    public function read(): string
    {
        $stream = $this->stream();
        if ($stream === null) {
            return '';
        }

        $given = (string) stream_get_contents($stream, self::LIMIT + 1);

        return (string) preg_replace('/\r?\n\z/', '', $given);
    }

    /** @return resource|null */
    private function stream()
    {
        return $this->stream ?? (defined('STDIN') ? STDIN : null);
    }
}
