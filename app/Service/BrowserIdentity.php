<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use MonkeysLegion\Auth\Guard\AuthManager;
use MonkeysLegion\Auth\Guard\SessionGuard;
use MonkeysLegion\Session\Contracts\SessionInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class BrowserIdentity
{
    public function __construct(private AuthManager $guards, private BrowserSessions $sessions)
    {
    }

    public function authenticate(ServerRequestInterface $request, SessionInterface $session): ?User
    {
        if (!$session->isStarted) {
            return null;
        }
        $guard = $this->guard();
        $guard->reset();
        // Do not use bearer credentials, remember-me cookies or a cached guard identity.
        $user = $guard->authenticate($request->withCookieParams([]));
        if (!$user instanceof User) {
            return null;
        }
        if (!$user->isVerified) {
            $this->logout($session);
            return $user; // Signal that email verification is required, not an authenticated identity.
        }
        if (!$this->sessions->touch($session, $user)) {
            $this->clear($session);
            return null;
        }
        return $user;
    }

    /** @param (\Closure(\PDO, array<string, mixed>): bool)|null $check */
    public function login(ServerRequestInterface $request, SessionInterface $session, User $user, ?\Closure $check = null): bool
    {
        if (!$session->isStarted || !$user->isVerified) {
            return false;
        }
        $this->sessions->close($session);
        $this->guard()->login($user);
        try {
            if ($this->sessions->open($session, $user, $request->getHeaderLine('User-Agent'), $check)) {
                $session->regenerateToken();
                return true;
            }
        } catch (\Throwable $error) {
            $this->clear($session);
            throw $error;
        }
        $this->clear($session);
        return false;
    }

    public function logout(SessionInterface $session): void
    {
        try {
            $this->sessions->close($session);
        } finally {
            $this->clear($session);
        }
    }

    public function clear(SessionInterface $session): void
    {
        $this->guard()->reset();
        $session->invalidate();
        $session->regenerateToken();
    }

    private function guard(): SessionGuard
    {
        $guard = $this->guards->guard('session');
        if (!$guard instanceof SessionGuard) {
            throw new \LogicException('Browser authentication requires the session guard.');
        }
        return $guard;
    }
}
