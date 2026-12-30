<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\UserRepository;
use App\Service\BrowserIdentity;
use App\Service\BrowserPasskeys;
use App\Service\DurablePasskeyVerifierFactory;
use MonkeysLegion\Auth\Contract\RateLimiterInterface;
use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Router\Attributes\Route;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\Template\Renderer;
use MonkeysLegion\WebAuthn\DTO\UserEntity;
use MonkeysLegion\WebAuthn\Enum\UserVerification;
use MonkeysLegion\WebAuthn\Exception\WebAuthnException;
use Psr\Http\Message\ServerRequestInterface;

final readonly class BrowserPasskeyController
{
    private const string ENROLL = 'starter.passkeys.enroll';
    private const string SIGN_IN = 'starter.passkeys.sign-in';

    public function __construct(
        private BrowserPasskeys $passkeys,
        private DurablePasskeyVerifierFactory $factory,
        private BrowserIdentity $identity,
        private UserRepository $users,
        private RateLimiterInterface $limiter,
        private Renderer $renderer,
    ) {
    }

    #[Route('GET', '/account/passkeys', name: 'browser.passkeys')]
    #[Route('GET', '/sign-in/passkey', name: 'browser.passkeys.sign-in')]
    public function page(ServerRequestInterface $request): Response
    {
        if (!$this->passkeys->enabled()) {
            return self::reply([], 404);
        }
        $session = self::session($request);
        if ($session === null) {
            return self::reply([], 503);
        }
        $manage = $request->getUri()->getPath() === '/account/passkeys';
        $user = $this->identity->authenticate($request, $session);
        if ($manage && $user === null) {
            return self::privateResponse(Response::redirect('/sign-in', 303));
        }
        if (!$manage && $user !== null) {
            return self::privateResponse(Response::redirect('/account', 303));
        }
        $credentials = [];
        $eligible = !$manage || $this->passkeys->eligible($user);
        if ($manage && $eligible && ($handle = $this->passkeys->handle($user)) !== null) {
            foreach ($this->factory->forSession($session)->getCredentials($handle) as $credential) {
                $credentials[] = ['id' => self::encode($credential->credentialId), 'created' => gmdate('Y-m-d H:i', $credential->createdAt) . ' UTC'];
            }
        }
        $nonce = $request->getAttribute('csp_nonce');
        return self::privateResponse(Response::html($this->renderer->render('auth.browser-passkeys', [
            'manage' => $manage, 'eligible' => $eligible, 'csrf' => $session->token(), 'credentials' => $credentials,
            'nonce' => is_string($nonce) ? $nonce : '',
        ])));
    }

    #[Route('POST', '/account/passkeys/options', name: 'browser.passkeys.options')]
    #[Route('POST', '/account/passkeys/enroll', name: 'browser.passkeys.enroll')]
    #[Route('POST', '/account/passkeys/remove', name: 'browser.passkeys.remove')]
    #[Route('POST', '/sign-in/passkey/options', name: 'browser.passkeys.login-options')]
    #[Route('POST', '/sign-in/passkey/finish', name: 'browser.passkeys.login-finish')]
    public function submit(ServerRequestInterface $request): Response
    {
        if (!$this->passkeys->enabled()) {
            return self::reply([], 404);
        }
        $session = self::session($request);
        if ($session === null || $request->getHeaderLine('Origin') !== $this->factory->origin()) {
            return self::reply([], 403);
        }
        $csrf = $request->getHeaderLine('X-CSRF-Token');
        if ($csrf === '' || !hash_equals($session->token(), $csrf)) {
            return self::reply([], 419);
        }
        $ip = $request->getAttribute('client_ip') ?? ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
        $ip = is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'unknown';
        if (!$this->limiter->attempt('browser-passkey-ip:' . $ip, 30, 60)) {
            return self::reply([], 429);
        }
        $body = $request->getParsedBody();
        $length = $request->getHeaderLine('Content-Length');
        if (!is_array($body) || ($length !== '' && (!ctype_digit($length) || (int) $length > 65536))
            || ($request->getBody()->getSize() ?? 0) > 65536) {
            return self::reply([], 422);
        }
        $path = $request->getUri()->getPath();
        $user = $this->identity->authenticate($request, $session);
        $uv = UserVerification::Required;
        try {
            if (str_starts_with($path, '/account/')) {
                if (!$this->passkeys->eligible($user)) {
                    return self::reply([], 403);
                }
                if (!$this->limiter->attempt('browser-passkey-account:' . $user->id, 12, 60)) {
                    return self::reply([], 429);
                }
                if ($path === '/account/passkeys/remove') {
                    $id = self::fields($body, ['id' => 1400])['id'];
                    $raw = base64_decode(strtr($id, '-_', '+/'), true);
                    return self::reply([], is_string($raw) && self::encode($raw) === $id
                        && $this->passkeys->proof($user, $body['password'] ?? null)
                        && $this->passkeys->remove($user, $raw) ? 200 : 422);
                }
                $verifier = $this->factory->forSession($session);
                if ($path === '/account/passkeys/options') {
                    $session->forget(self::ENROLL);
                    if (!$this->passkeys->proof($user, $body['password'] ?? null) || ($handle = $this->passkeys->provision($user)) === null
                        || count($verifier->getCredentials($handle)) >= 10) {
                        return self::reply([], 422);
                    }
                    $this->passkeys->purgeExpired();
                    $registrationOptions = $verifier->generateRegistrationOptions(new UserEntity($handle, $user->email, $user->name), userVerification: $uv);
                    $options = $registrationOptions->toArray();
                    // The verifier stores the raw handle; its browser DTO needs a Base64 representation.
                    $options['user'] = ['id' => base64_encode($handle)] + $registrationOptions->user->toArray();
                    $session->set(self::ENROLL, [$user->id, $user->getTokenVersion(), $handle, time() + 120, $options['challenge']]);
                    return self::reply($options);
                }
                $pending = $session->pull(self::ENROLL);
                $handle = $this->passkeys->handle($user);
                if ($handle === null || ($challenge = self::pendingChallenge($pending, $user->id, $user->getTokenVersion(), $handle)) === null) {
                    return self::reply([], 422);
                }
                $registration = self::fields($body, ['id' => 1400, 'clientDataJSON' => 4096, 'attestationObject' => 50000]);
                if (!$this->matchesChallenge($registration['clientDataJSON'], $challenge)) {
                    return self::reply([], 422);
                }
                $credential = $verifier->verifyRegistration($handle, $registration, $uv);
                return self::reply(['id' => self::encode($credential->credentialId)]);
            }
            if ($user !== null) {
                return self::reply([], 403);
            }
            if ($path === '/sign-in/passkey/options') {
                $session->forget(self::SIGN_IN);
                $session->forget(BrowserSessionController::CHALLENGE);
                $email = $body['email'] ?? null;
                if (!is_string($email) || strlen($email) > 254 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
                    return self::reply([], 422);
                }
                $email = strtolower(trim($email));
                if (!$this->limiter->attempt('browser-passkey-email:' . hash('sha256', $email), 8, 60)) {
                    return self::reply([], 429);
                }
                $user = $this->users->findByEmail($email);
                if ($this->passkeys->eligible($user) && ($handle = $this->passkeys->handle($user)) !== null) {
                    $verifier = $this->factory->forSession($session);
                    if ($verifier->getCredentials($handle) !== []) {
                        $this->passkeys->purgeExpired();
                        $options = $verifier->generateAuthenticationOptions($handle, $uv)->toArray();
                        $session->set(self::SIGN_IN, [$user->id, $user->getTokenVersion(), $handle, time() + 120, $options['challenge'], $email]);
                        return self::reply($options);
                    }
                }
                // Never fall back to discoverable authentication for ineligible accounts.
                return self::reply(['challenge' => base64_encode(random_bytes(32)), 'rpId' => parse_url($this->factory->origin(), PHP_URL_HOST),
                    'timeout' => 60000, 'userVerification' => 'required', 'allowCredentials' => [['type' => 'public-key', 'id' => base64_encode(random_bytes(32))]]]);
            }
            $pending = $session->pull(self::SIGN_IN);
            $email = is_array($pending) ? ($pending[5] ?? null) : null;
            $user = is_string($email) ? $this->users->findByEmail($email) : null;
            if (!$this->passkeys->eligible($user) || ($handle = $this->passkeys->handle($user)) === null
                || ($challenge = self::pendingChallenge($pending, $user->id, $user->getTokenVersion(), $handle)) === null) {
                return self::reply([], 401);
            }
            $verifier = $this->factory->forSession($session);
            $assertion = self::fields($body, ['id' => 1400, 'clientDataJSON' => 4096, 'authenticatorData' => 4096, 'signature' => 2048], ['userHandle' => 100]);
            if (!$this->matchesChallenge($assertion['clientDataJSON'], $challenge)) {
                return self::reply([], 401);
            }
            $credential = $verifier->verifyAuthentication($assertion, $handle, $uv);
            if (!$this->identity->login($request, $session, $user, $this->passkeys->loginCheck($user, $credential->credentialId, $handle))) {
                return self::reply([], 401);
            }
            $session->forget(self::ENROLL);
            $session->forget(BrowserSessionController::TOTP_SETUP);
            return self::reply(['redirect' => '/account']);
        } catch (WebAuthnException | \InvalidArgumentException | \JsonException) {
            return self::reply([], str_starts_with($path, '/sign-in/') ? 401 : 422);
        } catch (\PDOException | \LogicException) {
            return self::reply([], 503);
        }
    }

    private static function pendingChallenge(mixed $pending, int $id, int $version, string $handle): ?string
    {
        if (!is_array($pending) || ($pending[0] ?? null) !== $id || ($pending[1] ?? null) !== $version
            || ($pending[2] ?? null) !== $handle || !(($pending[3] ?? null) > time())) {
            return null;
        }
        $challenge = $pending[4] ?? null;
        return is_string($challenge) ? $challenge : null;
    }

    private function matchesChallenge(string $clientData, string $expected): bool
    {
        $client = json_decode(base64_decode(strtr($clientData, '-_', '+/'), true) ?: '', true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($client)) {
            return false;
        }
        $challenge = $client['challenge'] ?? null;
        return is_string($challenge) && ($client['origin'] ?? null) === $this->factory->origin()
            && hash_equals(rtrim(strtr($expected, '+/', '-_'), '='), $challenge);
    }

    /**
     * @param array<array-key, mixed> $body
     * @param array<string, int> $required
     * @param array<string, int> $optional
     * @return array<string, string>
     */
    private static function fields(array $body, array $required, array $optional = []): array
    {
        $values = [];
        foreach ($required + $optional as $key => $max) {
            if (isset($optional[$key]) && !array_key_exists($key, $body)) {
                continue;
            }
            $value = $body[$key] ?? null;
            if (!is_string($value) || $value === '' || strlen($value) > $max || !preg_match('/\A[A-Za-z0-9_-]+\z/', $value)) {
                throw new \InvalidArgumentException('Invalid passkey field.');
            }
            $values[$key] = $value;
        }
        return $values;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function session(ServerRequestInterface $request): ?SessionInterface
    {
        $session = $request->getAttribute('session');
        return $session instanceof SessionInterface && $session->isStarted ? $session : null;
    }

    /** @param array<string, mixed> $data */
    private static function reply(array $data, int $status = 200): Response
    {
        return self::privateResponse(Response::json($data, $status));
    }

    private static function privateResponse(Response $response): Response
    {
        return $response->withHeader('Cache-Control', 'private, no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }
}
