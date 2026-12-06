<?php

namespace App\Sso;

use RuntimeException;

final class SsoException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }
}
