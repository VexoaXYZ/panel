<?php

namespace App\Support\Imports;

/**
 * Why an import couldn't read what it was given, in words for the person
 * who gave it, and which field to fix when it's one of theirs.
 */
final class ImportFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
