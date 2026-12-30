<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controller\BrowserSessionController;
use App\Service\BrowserIdentity;
use App\Service\BrowserSessions;
use App\Service\TotpEnrollment;
use Laminas\Diactoros\ServerRequest;
use MonkeysLegion\Auth\Guard\AuthManager;
use MonkeysLegion\Auth\Guard\SessionGuard;
use MonkeysLegion\Auth\RateLimit\InMemoryRateLimiter;
use MonkeysLegion\Auth\Service\AuthService;
use MonkeysLegion\Auth\Service\JwtService;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Auth\Storage\InMemorySession;
use MonkeysLegion\Auth\Storage\InMemoryTokenStorage;
use MonkeysLegion\Auth\TwoFactor\TotpProvider;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\DI\Container;
use MonkeysLegion\Encryption\Encrypter;
use MonkeysLegion\Encryption\Key\Key;
use MonkeysLegion\Framework\Auth\DatabaseUserProvider;
use MonkeysLegion\Inertia\Inertia;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Template\Compiler;
use MonkeysLegion\Template\Loader;
use MonkeysLegion\Template\Parser;
use MonkeysLegion\Template\Renderer;
use MonkeysLegion\Vite\ViteManifest;
use PDO;
use PHPUnit\Framework\TestCase;

final class BrowserTotpTest extends TestCase
{
    use AssertsFixtureResponses;

    public function testEnrollmentRecoveryReplayAndDisable(): void
    {
        $root = dirname(__DIR__, 2);
        $db = new PDO('sqlite::memory:');
        $db->exec((string) file_get_contents($root . '/database/migrations/totp-enrollment.sql'));
        $db->exec((string) file_get_contents($root . '/database/migrations/browser-sessions.sql'));
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, password_hash TEXT, '
            . 'token_version INT, remember_token TEXT, two_factor_secret TEXT, email_verified_at TEXT)');
        $hasher = new PasswordHasher(algorithm: PASSWORD_BCRYPT, bcryptCost: 4);
        $password = 'Fixture-password1!';
        $email = 'member@example.test';
        $db->prepare('INSERT INTO users VALUES (1, ?, ?, 1, ?, NULL, ?)')->execute([
            $email, $hasher->hash($password), str_repeat('a', 64), '2026-01-01 00:00:00',
        ]);
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($db);
        $encrypter = new Encrypter(Key::generate());
        $totp = new TotpProvider();
        $replay = new InMemoryTokenStorage();
        $limiter = new InMemoryRateLimiter();
        $users = new DatabaseUserProvider($connection, passwordColumn: 'password_hash');
        $guard = new SessionGuard($session = new InMemorySession(), $users);
        $auth = new AuthService(
            $users,
            $hasher,
            new JwtService(bin2hex(random_bytes(32))),
            rateLimiter: $limiter,
            twoFactor: $totp,
            challengeReplayStore: $replay,
            totpReplayStore: $replay
        );
        $parser = new Parser();
        $tmp = sys_get_temp_dir() . '/ml-inertia-totp-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($tmp, 0700));
        try {
            $previous = Container::instance();
        } catch (\MonkeysLegion\DI\Exceptions\ServiceResolveException) {
            $previous = null;
        }
        Container::setInstance(new Container([ConnectionInterface::class => $connection, Encrypter::class => $encrypter]));
        try {
            $renderer = new Renderer($parser, new Compiler($parser), new Loader($root . '/resources/views', $tmp), false, $tmp);
            $devices = new BrowserSessions($connection, new Config([]));
            $controller = new BrowserSessionController(
                $auth,
                new BrowserIdentity(new AuthManager('session')->register('session', $guard), $devices),
                $renderer,
                new Inertia(),
                new ViteManifest($root . '/public/build/manifest.json'),
                $devices,
                totp: new TotpEnrollment($connection, $hasher, $totp, $encrypter),
                limiter: $limiter,
                replay: $replay
            );
            $request = new ServerRequest()->withAttribute('session', $session)->withHeader('X-Inertia', 'true');
            $credentials = $request->withMethod('POST')->withParsedBody(['email' => $email, 'password' => $password]);
            self::assertSame('/sign-in', $controller->beginTotp($credentials->withCookieParams([
                '_ml_remember' => '1|' . str_repeat('a', 64),
            ]))->getHeaderLine('Location'));
            self::assertSame('/account', $controller->login($credentials)->getHeaderLine('Location'));
            self::assertSame(422, $controller->beginTotp($credentials->withParsedBody(['password' => ['bad']]))->getStatusCode());
            $setup = $controller->beginTotp($credentials);
            self::assertSame(200, $setup->getStatusCode());
            self::assertSame('private, no-store', $setup->getHeaderLine('Cache-Control'));
            self::assertFalse($setup->hasHeader('X-Inertia'));
            self::assertSame(1, preg_match('/<code>([A-Z2-7]+)<\/code>/', (string) $setup->getBody(), $match));
            $secret = $match[1] ?? null;
            self::assertIsString($secret);
            self::assertStringNotContainsString($secret, (string) self::queryFixture($db, 'SELECT secret_ciphertext FROM auth_totp_enrollments')->fetchColumn());
            self::assertNull(self::queryFixture($db, 'SELECT two_factor_secret FROM users')->fetchColumn());
            $oldSession = new InMemorySession();
            $oldGuard = new SessionGuard($oldSession, $users);
            $oldGuard->loginUsingId(1);
            if (time() % 30 >= 28) {
                sleep(30 - time() % 30);
            }
            $step = intdiv(time(), 30);
            $generate = new \ReflectionMethod($totp, 'generateCode');
            $first = $generate->invoke($totp, $secret, $step - 1);
            $confirm = $request->withMethod('POST')->withParsedBody(['code' => $first]);
            self::assertSame(422, $controller->confirmTotp($confirm->withParsedBody(['code' => 'not-a-code']))->getStatusCode());
            $db->exec('UPDATE auth_totp_enrollments SET expires_at = 0');
            self::assertSame(422, $controller->confirmTotp($confirm)->getStatusCode());
            self::assertNull(self::queryFixture($db, 'SELECT two_factor_secret FROM users')->fetchColumn());
            $db->exec('UPDATE auth_totp_enrollments SET expires_at = ' . (time() + 600));
            $success = $controller->confirmTotp($confirm);
            self::assertSame(200, $success->getStatusCode());
            self::assertNull(self::queryFixture($db, 'SELECT remember_token FROM users')->fetchColumn());
            self::assertStringStartsWith('enc:v1:', (string) self::queryFixture($db, 'SELECT two_factor_secret FROM users')->fetchColumn());
            self::assertSame(8, preg_match_all('/<code>([A-F0-9]{32})<\/code>/', (string) $success->getBody(), $matches));
            self::assertContains(hash('sha256', $matches[1][0]), self::queryFixture($db, 'SELECT digest FROM auth_totp_recovery_codes')->fetchAll(PDO::FETCH_COLUMN));
            $oldGuard->reset();
            self::assertNull($oldGuard->authenticate($request));
            self::assertSame('/sign-in', $controller->confirmTotp($confirm)->getHeaderLine('Location'));
            self::assertSame('/sign-in/two-factor', $controller->login($credentials)->getHeaderLine('Location'));
            self::assertSame(401, $controller->verify($confirm)->getStatusCode());
            $backup = $confirm->withParsedBody(['code' => strtolower($matches[1][0])]);
            self::assertSame('/sign-in/two-factor', $controller->login($credentials)->getHeaderLine('Location'));
            self::assertSame('/account', $controller->verify($backup)->getHeaderLine('Location'));
            self::assertEquals(7, self::queryFixture($db, 'SELECT COUNT(*) FROM auth_totp_recovery_codes')->fetchColumn());
            $controller->logout($request);
            self::assertSame('/sign-in/two-factor', $controller->login($credentials)->getHeaderLine('Location'));
            self::assertSame(401, $controller->verify($backup)->getStatusCode());
            self::assertSame('/account', $controller->verify($confirm->withParsedBody(['code' => $matches[1][1]]))->getHeaderLine('Location'));
            $manage = $credentials->withParsedBody(['password' => $password, 'code' => $generate->invoke($totp, $secret, $step)]);
            $replacement = $controller->regenerateRecoveryCodes($manage);
            self::assertSame(200, $replacement->getStatusCode());
            self::assertEquals(8, self::queryFixture($db, 'SELECT COUNT(*) FROM auth_totp_recovery_codes')->fetchColumn());
            self::assertSame(8, preg_match_all('/<code>([A-F0-9]{32})<\/code>/', (string) $replacement->getBody(), $new));
            self::assertSame([], array_intersect($matches[1], $new[1]));
            self::assertSame('/sign-in/two-factor', $controller->login($credentials)->getHeaderLine('Location'));
            self::assertSame('/account', $controller->verify($confirm->withParsedBody(['code' => $new[1][0]]))->getHeaderLine('Location'));
            self::assertSame(422, $controller->disableTotp($manage)->getStatusCode());
            self::assertSame('/sign-in', $controller->disableTotp($manage->withParsedBody([
                'password' => $password, 'code' => $generate->invoke($totp, $secret, $step + 1),
            ]))->getHeaderLine('Location'));
            self::assertNull(self::queryFixture($db, 'SELECT two_factor_secret FROM users')->fetchColumn());
            self::assertEquals(0, self::queryFixture($db, 'SELECT COUNT(*) FROM auth_totp_recovery_codes')->fetchColumn());
            self::assertSame('/account', $controller->login($credentials)->getHeaderLine('Location'));
        } finally {
            if ($previous === null) {
                Container::resetInstance();
            } else {
                Container::setInstance($previous);
            }
            self::removeFixtureDirectory($tmp);
        }
    }
}
