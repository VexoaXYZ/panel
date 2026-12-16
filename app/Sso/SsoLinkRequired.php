<?php

namespace App\Sso;

use App\Models\User;
use RuntimeException;

final class SsoLinkRequired extends RuntimeException
{
    public function __construct(public readonly User $user)
    {
        parent::__construct('Sign in to your ServerOS account once to link it.');
    }
}
