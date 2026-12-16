<?php

namespace App\Sso;

use Illuminate\Session\CookieSessionHandler;
use Illuminate\Session\SessionManager;
use SessionHandlerInterface;

class SessionKiller
{
    public function __construct(private readonly SessionManager $sessions) {}

    public function destroy(string $sessionId): bool
    {
        if ($sessionId === '' || ! $this->canDestroy()) {
            return false;
        }

        return $this->handler()->destroy($sessionId);
    }

    public function canDestroy(): bool
    {
        return ! $this->handler() instanceof CookieSessionHandler;
    }

    private function handler(): SessionHandlerInterface
    {
        return $this->sessions->driver()->getHandler();
    }
}
