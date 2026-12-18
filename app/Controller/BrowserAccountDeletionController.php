<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\AccountDeletion;
use App\Service\BrowserIdentity;
use MonkeysLegion\Auth\Contract\RateLimiterInterface;
use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Router\Attributes\Route;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\Template\Renderer;
use PDOException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

final readonly class BrowserAccountDeletionController
{
    public function __construct(
        private BrowserIdentity $identity,
        private AccountDeletion $deletion,
        private RateLimiterInterface $limiter,
        private Renderer $renderer,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('GET', '/account/delete', name: 'browser.delete.form')]
    public function form(ServerRequestInterface $request): Response
    {
        return $this->handle($request, false);
    }

    // Global session CSRF middleware validates the form token before this route runs.
    #[Route('POST', '/account/delete', name: 'browser.delete.submit')]
    public function delete(ServerRequestInterface $request): Response
    {
        return $this->handle($request, true);
    }

    private function handle(ServerRequestInterface $request, bool $submit): Response
    {
        $session = $request->getAttribute('session');
        if (!$session instanceof SessionInterface || !$session->isStarted) {
            return self::privateResponse(Response::html('Account deletion requires a browser session.', 503));
        }
        $user = $this->identity->authenticate($request, $session);
        if ($user === null || !$user->isVerified) {
            return self::redirect($user === null ? '/sign-in' : '/verify-email');
        }
        if (!$submit) {
            return $this->view($session, $user);
        }
        if (!$this->limiter->attempt('browser-delete-account:' . $user->id, 5, 600)) {
            return $this->view($session, $user, 'Too many attempts. Try again later.', 429);
        }
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $password = $body['password'] ?? null;
        $input = $body['code'] ?? null;
        $code = is_string($input) && strlen($input) <= 16 ? trim($input) : '';
        try {
            $deleted = ($body['confirm'] ?? null) === 'delete' && is_string($password)
                && $this->deletion->delete($user, $session, $password, $code);
        } catch (PDOException $error) {
            // A driver message can contain personal data. Do not log it or the form fields.
            $this->logger->warning('Account deletion could not be committed.', ['sqlstate' => $error->getCode()]);
            return $this->view($session, $user, 'Could not delete the account. Try again or contact support.', 409);
        }
        if (!$deleted) {
            return $this->view($session, $user, 'Deletion was not accepted. Check your credentials and confirmation.', 422);
        }
        $this->identity->clear($session);
        return self::redirect('/sign-in');
    }

    private function view(SessionInterface $session, User $user, string $error = '', int $status = 200): Response
    {
        return self::privateResponse(Response::html($this->renderer->render('auth.account-deletion', [
            'csrf' => $session->token(),
            'requiresTotp' => $user->hasTwoFactorEnabled(),
            'error' => $error,
        ]), $status));
    }

    private static function redirect(string $path): Response
    {
        return self::privateResponse(Response::redirect($path, 303));
    }

    private static function privateResponse(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'private, no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }
}
