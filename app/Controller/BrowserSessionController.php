<?php

declare(strict_types=1);

namespace App\Controller;

use App\Controller\Api\AccountActionController;
use App\Dto\PreviewDemoRequest;
use App\Entity\User;
use App\Middleware\ValidationPreviewDemo;
use App\Service\BrowserIdentity;
use App\Service\BrowserSessions;
use App\Service\TotpEnrollment;
use MonkeysLegion\Auth\Contract\ChallengeReplayStoreInterface;
use MonkeysLegion\Auth\Contract\RateLimiterInterface;
use MonkeysLegion\Auth\Contract\TotpReplayStoreInterface;
use MonkeysLegion\Auth\DTO\AuthResult;
use MonkeysLegion\Auth\Exception\AuthException;
use MonkeysLegion\Auth\Exception\RateLimitExceededException;
use MonkeysLegion\Auth\Exception\UserAlreadyExistsException;
use MonkeysLegion\Auth\Service\AuthService;
use MonkeysLegion\Auth\Service\JwtService;
use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Inertia\Inertia;
use MonkeysLegion\Router\Attributes\Route;
use MonkeysLegion\Router\Attributes\Throttle;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\Template\Renderer;
use MonkeysLegion\Vite\ViteManifest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class BrowserSessionController
{
    public const string CHALLENGE = 'starter.browser_2fa';
    public const string TOTP_SETUP = 'starter.totp_setup';
    private const string EMAIL_NOTICE = 'If the account is eligible, a verification code will be sent.';

    public function __construct(
        private AuthService $auth,
        private BrowserIdentity $identity,
        private Renderer $renderer,
        private Inertia $inertia,
        private ViteManifest $vite,
        private BrowserSessions $devices,
        private ?AccountActionController $actions = null,
        private ?TotpEnrollment $totp = null,
        private ?RateLimiterInterface $limiter = null,
        private ?ChallengeReplayStoreInterface $replay = null,
        private ?\App\Service\BrowserPasskeys $passkeys = null,
        private ?ValidationPreviewDemo $previewDemo = null,
    ) {
    }

    #[Route('GET', '/sign-in', name: 'browser.sign-in')]
    public function form(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        return $session === null ? self::unavailable() : $this->view(
            $request,
            $session,
            'sign-in',
            notice: $session->pull('starter.email_verified') === true ? 'Email verified. You can now sign in.' : ''
        );
    }

    #[Route('POST', '/sign-in', name: 'browser.sign-in.submit')]
    #[Throttle(max: 5, per: 60)]
    public function login(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $body = $request->getParsedBody();
        $email = is_array($body) ? ($body['email'] ?? null) : null;
        $password = is_array($body) ? ($body['password'] ?? null) : null;
        $session->forget(self::CHALLENGE);
        $session->forget(self::TOTP_SETUP);
        if (!is_string($email) || strlen($email) > 254 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)
            || !is_string($password) || $password === '' || strlen($password) > 72) {
            return $this->view($request, $session, 'sign-in', 'Invalid credentials.', 422);
        }
        $ip = $request->getAttribute('client_ip', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        try {
            $result = $this->auth->login(
                strtolower(trim($email)),
                $password,
                is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null
            );
        } catch (AuthException) {
            return $this->view($request, $session, 'sign-in', 'Sign-in was not accepted.', 401);
        }
        if ($result->requires2FA && $result->challengeToken !== null) {
            $session->set(self::CHALLENGE, $result->challengeToken);
            return self::redirect('/sign-in/two-factor');
        }
        return $this->complete($request, $session, $result);
    }

    #[Route('GET', '/sign-in/two-factor', name: 'browser.two-factor')]
    public function challenge(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        return $session !== null && $session->has(self::CHALLENGE) ? $this->view($request, $session, 'two-factor') : self::redirect('/sign-in');
    }

    #[Route('POST', '/sign-in/two-factor', name: 'browser.two-factor.submit')]
    #[Throttle(max: 5, per: 60)]
    public function verify(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        $challenge = $session?->get(self::CHALLENGE);
        if ($session === null || !is_string($challenge)) {
            return self::redirect('/sign-in');
        }
        $body = $request->getParsedBody();
        $code = is_array($body) ? ($body['code'] ?? null) : null;
        if (!is_string($code) || strlen($code) > 128 || trim($code) === '') {
            return $this->view($request, $session, 'two-factor', 'Enter an authenticator or recovery code.', 422);
        }
        try {
            return $this->complete($request, $session, $this->auth->verify2FA($challenge, trim($code)));
        } catch (AuthException) {
            return $this->view($request, $session, 'two-factor', 'The code was not accepted. Restart sign-in if it expired.', 401);
        }
    }

    #[Route('GET', '/account', name: 'browser.account')]
    public function account(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $user = $this->identity->authenticate($request, $session);
        if ($user === null) {
            return self::redirect('/sign-in');
        }
        if (!$user->isVerified) {
            return self::redirect('/verify-email');
        }
        return $this->view(
            $request,
            $session,
            'account',
            extra: $this->accountProps($session, $user)
        );
    }

    #[Route(
        'POST',
        '/account/validation-preview-demo',
        name: 'browser.validation-preview-demo',
        middleware: [ValidationPreviewDemo::class],
    )]
    public function savePreviewDemo(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        $dto = $request->getAttribute('dto');
        if ($session === null || !$dto instanceof PreviewDemoRequest) {
            return self::unavailable();
        }
        $saved = ['label' => $dto->label, 'quantity' => $dto->quantity, 'includeNote' => $dto->includeNote];
        $session->set('starter.validation_preview_demo', $saved);
        return Response::json(['saved' => $saved]);
    }

    #[Route('POST', '/account/sessions/revoke', name: 'browser.sessions.revoke')]
    public function revokeSession(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $user = $this->identity->authenticate($request, $session);
        if ($user === null || !$user->isVerified) {
            return self::redirect($user === null ? '/sign-in' : '/verify-email');
        }
        $body = $request->getParsedBody();
        $id = is_array($body) ? ($body['device'] ?? null) : null;
        if (!is_string($id) || preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1
            || !$this->devices->revokeOther($session, $user, $id)) {
            return $this->accountError($request, $session, $user, 'That other browser session was not found.', 404);
        }
        return self::redirect('/account');
    }

    #[Route('POST', '/account/two-factor/begin', name: 'browser.totp.begin')]
    public function beginTotp(ServerRequestInterface $request): ResponseInterface
    {
        return $this->manageTotp($request, 'begin');
    }

    #[Route('POST', '/account/two-factor/confirm', name: 'browser.totp.confirm')]
    public function confirmTotp(ServerRequestInterface $request): ResponseInterface
    {
        return $this->manageTotp($request, 'confirm');
    }

    #[Route('POST', '/account/two-factor/recovery-codes', name: 'browser.totp.recovery')]
    public function regenerateRecoveryCodes(ServerRequestInterface $request): ResponseInterface
    {
        return $this->manageTotp($request, 'regenerate');
    }

    #[Route('POST', '/account/two-factor/disable', name: 'browser.totp.disable')]
    public function disableTotp(ServerRequestInterface $request): ResponseInterface
    {
        return $this->manageTotp($request, 'disable');
    }

    private function manageTotp(ServerRequestInterface $request, string $operation): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $user = $this->identity->authenticate($request, $session);
        if ($user === null) {
            return self::redirect('/sign-in');
        }
        if (!$user->isVerified) {
            return self::redirect('/verify-email');
        }
        if ($this->totp === null || $this->limiter === null || !$this->replay instanceof TotpReplayStoreInterface) {
            return $this->accountError($request, $session, $user, 'Two-factor management is unavailable.', 503);
        }
        $id = $user->id;
        $version = $user->getTokenVersion();
        if (!$this->limiter->attempt('browser-totp-enroll:' . $id, 10, 600)) {
            return $this->accountError($request, $session, $user, 'Too many requests. Try again later.', 429);
        }
        $data = $request->getParsedBody();
        $password = is_array($data) && is_string($data['password'] ?? null) ? $data['password'] : '';
        $code = is_array($data) && is_string($data['code'] ?? null) ? trim($data['code']) : '';
        if ($operation === 'begin') {
            $setup = $this->totp->begin($id, $version, $password);
            if ($setup !== null) {
                // Keep the pending token server-side and this secret out of Inertia history state.
                $session->set(self::TOTP_SETUP, $setup['setup_token']);
                return $this->totpPage($session, provisioningUri: $setup['provisioning_uri']);
            }
        } elseif ($operation === 'confirm') {
            $token = $session->get(self::TOTP_SETUP);
            if (is_string($token)) {
                $codes = $this->totp->confirm($id, $version, $token, $code, $this->replay);
                if ($codes !== null) {
                    return $this->finishTotpChange($session, $codes);
                }
                return $this->totpPage($session, error: 'Invalid or expired authenticator code. Restart setup if it expired.');
            }
        } else {
            $codes = $this->totp->manage($id, $version, $password, $code, $operation === 'disable', $this->replay);
            if ($codes !== null) {
                return $this->finishTotpChange($session, $codes);
            }
        }
        return $this->accountError($request, $session, $user, 'Two-factor action could not be completed.', 422);
    }

    private function totpAvailable(): bool
    {
        return $this->totp !== null && $this->limiter !== null && $this->replay instanceof TotpReplayStoreInterface;
    }

    /** @return array<string, mixed> */
    private function accountProps(SessionInterface $session, User $user): array
    {
        $props = ['totpEnabled' => $user->hasTwoFactorEnabled(), 'totpAvailable' => $this->totpAvailable(),
            'devices' => $this->devices->active($session, $user)];
        if ($this->previewDemo?->enabled()) {
            $props['validationPreviewDemo'] = [
                'saved' => $session->get('starter.validation_preview_demo'),
            ];
        }
        return $props;
    }

    private function accountError(ServerRequestInterface $request, SessionInterface $session, User $user, string $error, int $status): ResponseInterface
    {
        return $this->view(
            $request,
            $session,
            'account',
            $error,
            $status,
            extra: $this->accountProps($session, $user)
        );
    }

    /** @param list<string> $codes */
    private function finishTotpChange(SessionInterface $session, array $codes): ResponseInterface
    {
        // The database also revokes every previous session, challenge and token version.
        $this->identity->logout($session);
        return $codes === [] ? self::redirect('/sign-in') : $this->totpPage($session, codes: $codes);
    }

    /** @param list<string> $codes */
    private function totpPage(SessionInterface $session, string $provisioningUri = '', string $error = '', array $codes = []): ResponseInterface
    {
        parse_str((string) parse_url($provisioningUri, PHP_URL_QUERY), $params);
        return Response::html($this->renderer->render('auth.totp', [
            'csrf' => $session->token(), 'uri' => $provisioningUri, 'key' => $params['secret'] ?? '',
            'error' => $error, 'codes' => $codes,
        ]), $error === '' ? 200 : 422)->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    #[Route('POST', '/sign-out', name: 'browser.sign-out')]
    public function logout(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $this->identity->logout($session);
        return self::redirect('/sign-in');
    }

    #[Route('GET', '/sign-up', name: 'browser.sign-up')]
    public function signUpForm(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        return $session === null ? self::unavailable() : $this->view($request, $session, 'sign-up');
    }

    #[Route('POST', '/sign-up', name: 'browser.sign-up.submit')]
    public function signUp(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        if (!$this->actions?->canDeliver()) {
            return $this->view($request, $session, 'sign-up', 'Sign-up is temporarily unavailable.', 503);
        }

        $body = (array) $request->getParsedBody();
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        $password = $body['password'] ?? null;
        if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name) < 2 || mb_strlen($name) > 100
            || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !is_string($password) || !mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")
            || mb_strlen($password) < 8 || strlen($password) > 72
            || $password !== ($body['password_confirmation'] ?? null)) {
            return $this->view($request, $session, 'sign-up', 'Check your name, email, and matching passwords.', 422);
        }

        $ip = $request->getAttribute('client_ip', $request->getServerParams()['REMOTE_ADDR'] ?? null);
        try {
            $this->auth->register(
                $email,
                $password,
                ['name' => $name],
                is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null
            );
        } catch (UserAlreadyExistsException) {
            // Do not replace the account or send mail on a duplicate signup.
            return $this->verificationRequested($session);
        } catch (RateLimitExceededException) {
            return $this->view($request, $session, 'sign-up', 'Too many requests. Try again later.', 429);
        } catch (\InvalidArgumentException) {
            return $this->view($request, $session, 'sign-up', 'Choose a password that meets the password policy.', 422);
        }

        // Use the same throttled delivery path as a standalone resend. Neither path signs the user in.
        return $this->sendVerification($request, $session, $email);
    }

    #[Route('GET', '/verify-email', name: 'browser.verify-email')]
    public function verificationForm(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        return $session === null ? self::unavailable() : $this->view(
            $request,
            $session,
            'verify-email',
            notice: $session->pull('starter.email_notice') === true ? self::EMAIL_NOTICE : ''
        );
    }

    #[Route('POST', '/verify-email/request', name: 'browser.verify-email.request')]
    public function requestVerification(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $email = ((array) $request->getParsedBody())['email'] ?? null;
        return $this->sendVerification($request, $session, $email);
    }

    #[Route('POST', '/verify-email', name: 'browser.verify-email.submit')]
    public function confirmVerification(ServerRequestInterface $request): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $status = $this->actions?->confirmEmail($request)->getStatusCode();
        if ($status === 200) {
            $session->set('starter.email_verified', true);
            return self::redirect('/sign-in');
        }
        return match ($status) {
            422 => $this->view($request, $session, 'verify-email', 'Invalid or expired code.', 422),
            429 => $this->view($request, $session, 'verify-email', 'Too many requests. Try again later.', 429),
            default => $this->view($request, $session, 'verify-email', 'Email verification is temporarily unavailable.', 503),
        };
    }

    private function sendVerification(ServerRequestInterface $request, SessionInterface $session, mixed $email): ResponseInterface
    {
        $status = $this->actions?->requestEmail($request->withParsedBody(['email' => $email]))->getStatusCode();
        return match ($status) {
            202 => $this->verificationRequested($session),
            429 => $this->view($request, $session, 'verify-email', 'Too many requests. Try again later.', 429),
            default => $this->view($request, $session, 'verify-email', 'Email delivery is temporarily unavailable.', 503),
        };
    }

    private function verificationRequested(SessionInterface $session): Response
    {
        $session->set('starter.email_notice', true);
        return self::redirect('/verify-email');
    }

    #[Route('GET', '/forgot-password', name: 'browser.forgot-password')]
    #[Route('POST', '/forgot-password', name: 'browser.forgot-password.submit')]
    public function forgotPassword(ServerRequestInterface $request): ResponseInterface
    {
        return $this->passwordAction($request, false);
    }

    #[Route('GET', '/reset-password', name: 'browser.reset-password')]
    #[Route('POST', '/reset-password', name: 'browser.reset-password.submit')]
    public function resetPassword(ServerRequestInterface $request): ResponseInterface
    {
        return $this->passwordAction($request, true);
    }

    private function passwordAction(ServerRequestInterface $request, bool $reset): ResponseInterface
    {
        $session = $this->session($request);
        if ($session === null) {
            return self::unavailable();
        }
        $screen = $reset ? 'reset-password' : 'forgot-password';
        if ($request->getMethod() === 'GET') {
            return $this->view(
                $request,
                $session,
                $screen,
                notice: !$reset && $session->pull('starter.reset_link_requested') === true
                    ? 'If the account is eligible, a reset link will be sent.' : ''
            );
        }
        // Inertia receives the same generic result and rate limits as the API.
        $status = $reset ? $this->actions?->confirmPassword($request)->getStatusCode()
            : $this->actions?->requestPassword($request)->getStatusCode();
        if ($status === 202 && !$reset) {
            $session->set('starter.reset_link_requested', true);
            return self::redirect('/forgot-password');
        }
        if ($status === 200 && $reset) {
            $session->forget(self::CHALLENGE);
            $session->forget(self::TOTP_SETUP);
            $session->regenerateToken();
            return self::redirect('/sign-in');
        }
        return match ($status) {
            422 => $this->view($request, $session, $screen, 'Invalid or expired link, or invalid password. Reopen the email link to try again.', 422),
            429 => $this->view($request, $session, $screen, 'Too many requests. Try again later.', 429),
            default => $this->view($request, $session, $screen, 'Password reset is temporarily unavailable.', 503),
        };
    }

    private function complete(ServerRequestInterface $request, SessionInterface $session, AuthResult $result): ResponseInterface
    {
        if (!$result->success || $result->user === null) {
            return $this->view($request, $session, 'sign-in', 'Sign-in was not accepted.', 401);
        }
        if (!$result->user instanceof User || !$result->user->isVerified) {
            $session->forget(self::CHALLENGE);
            return self::redirect('/verify-email');
        }
        if (!$this->identity->login($request, $session, $result->user)) {
            return $this->view($request, $session, 'sign-in', 'Sign-in was not accepted. Please try again.', 401);
        }
        $session->forget(self::CHALLENGE);
        $session->forget(self::TOTP_SETUP);
        return self::redirect('/account');
    }

    private function session(ServerRequestInterface $request): ?SessionInterface
    {
        $session = $request->getAttribute('session');
        return defined(JwtService::class . '::TYPE_ACCESS') && $session instanceof SessionInterface && $session->isStarted
            ? $session : null;
    }

    /** @param array<string, mixed> $extra */
    private function view(ServerRequestInterface $request, SessionInterface $session, string $screen, string $error = '', int $status = 200, string $notice = '', array $extra = []): ResponseInterface
    {
        $page = $this->inertia->render('Auth/BrowserSession', [
            'screen' => $screen, 'csrf' => $session->token(), 'error' => $error, 'notice' => $notice,
            'passkeysEnabled' => $this->passkeys?->enabled() ?? false,
        ] + $extra)->toResponse($request->withHeader('X-Inertia', 'true'));
        if (!$request->hasHeader('X-Inertia')) {
            $nonce = $request->getAttribute('csp_nonce');
            $script = $this->vite->getAsset('resources/js/app.tsx');
            if ($script === null) {
                return Response::html('Build the Inertia assets before opening the sign-in page.', 503)
                    ->withHeader('Cache-Control', 'private, no-store')->withHeader('Vary', 'X-Inertia');
            }
            $page = Response::html($this->renderer->render('auth.browser-session', [
                'page' => (string) $page->getBody(), 'nonce' => is_string($nonce) ? $nonce : '',
                'script' => '/build/' . $script,
            ]), $status)->withHeader('Vary', 'X-Inertia');
        }
        return $page->withStatus($status)->withHeader('Cache-Control', 'private, no-store');
    }

    private static function redirect(string $path): Response
    {
        return Response::redirect($path, 303)->withHeader('Cache-Control', 'private, no-store');
    }

    private static function unavailable(): Response
    {
        return Response::html('Browser sign-in requires the compatible Auth candidate and sessions.', 503)
            ->withHeader('Cache-Control', 'no-store');
    }
}
