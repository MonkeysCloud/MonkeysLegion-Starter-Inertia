<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controller\BrowserAccountDeletionController;
use App\Entity\User;
use App\Service\AccountDeletion;
use App\Service\BrowserIdentity;
use App\Service\BrowserSessions;
use App\Service\StarterAccountService;
use App\Service\TotpEnrollment;
use Laminas\Diactoros\ServerRequest;
use MonkeysLegion\Auth\Exception\TokenInvalidException;
use MonkeysLegion\Auth\Guard\AuthManager;
use MonkeysLegion\Auth\Guard\JwtGuard;
use MonkeysLegion\Auth\Guard\SessionGuard;
use MonkeysLegion\Auth\RateLimit\InMemoryRateLimiter;
use MonkeysLegion\Auth\Service\AccountAction;
use MonkeysLegion\Auth\Service\AuthService;
use MonkeysLegion\Auth\Service\JwtService;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Auth\Storage\InMemorySession;
use MonkeysLegion\Auth\Storage\InMemoryTokenStorage;
use MonkeysLegion\Auth\TwoFactor\TotpProvider;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Encryption\Encrypter;
use MonkeysLegion\Encryption\Key\Key;
use MonkeysLegion\Framework\Auth\DatabaseUserProvider;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Session\Drivers\FileDriver;
use MonkeysLegion\Session\Middleware\VerifyCsrfToken;
use MonkeysLegion\Session\SessionManager;
use MonkeysLegion\Template\Compiler;
use MonkeysLegion\Template\Loader;
use MonkeysLegion\Template\Parser;
use MonkeysLegion\Template\Renderer;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;

final class BrowserAccountDeletionTest extends TestCase
{
    private const string PASSWORD = 'Fixture-password1!';
    private const string ORIGIN = 'https://example.test';
    private const string REMEMBER = '1|aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private PDO $db;
    private string $dir;
    private SessionManager $session;
    private BrowserIdentity $identity;
    private BrowserSessions $sessions;
    private BrowserAccountDeletionController $controller;
    private AccountDeletion $deletion;
    private StarterAccountService $actions;
    private TotpEnrollment $enrollment;
    private DatabaseUserProvider $users;
    private TotpProvider $totp;
    private InMemoryTokenStorage $replay;
    private Encrypter $encrypter;
    private JwtService $jwt;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->dir = sys_get_temp_dir() . '/ml-inertia-deletion-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->dir, 0700));
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, password_hash TEXT, '
            . 'token_version INT, remember_token TEXT, two_factor_secret TEXT, email_verified_at TEXT, updated_at TEXT)');
        foreach (['database/migrations/totp-enrollment.sql', 'database/migrations/browser-sessions.sql',
            'vendor/monkeyscloud/monkeyslegion-auth/migrations/account-actions.sql'] as $schema) {
            $this->db->exec((string) file_get_contents($root . '/' . $schema));
        }
        $this->db->exec('CREATE TABLE api_keys (user_id INTEGER REFERENCES users(id) ON DELETE CASCADE)');
        $this->db->exec('CREATE TABLE protected_content (user_id INTEGER REFERENCES users(id) ON DELETE RESTRICT)');
        $passwords = new PasswordHasher(algorithm: PASSWORD_BCRYPT, bcryptCost: 4);
        $fixtures = $this->db->prepare('INSERT INTO users VALUES (?, ?, ?, 1, ?, NULL, ?, ?)');
        foreach ([1, 10] as $id) {
            $fixtures->execute([$id, "member$id@example.test", $passwords->hash(self::PASSWORD),
                hash('sha256', substr(self::REMEMBER, 2)), '2026-01-01 00:00:00', '2026-01-01 00:00:00']);
            $this->db->exec('INSERT INTO api_keys VALUES (' . $id . ')');
            $this->db->prepare('INSERT INTO auth_totp_recovery_codes VALUES (?, ?)')->execute([$id, hash('sha256', str_repeat('A', 32))]);
            $this->db->prepare('INSERT INTO auth_totp_enrollments VALUES (?, ?, 1, ?, ?)')
                ->execute([hash('sha256', (string) $id), $id, 'fixture', time() + 600]);
        }
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($this->db);
        $this->users = new DatabaseUserProvider($connection, passwordColumn: 'password_hash');
        $this->session = new SessionManager(new FileDriver($this->dir));
        $this->session->start();
        $guard = new SessionGuard($this->session, $this->users);
        $config = new Config(['app' => ['key' => 'base64:' . base64_encode(random_bytes(32))]]);
        $this->sessions = new BrowserSessions($connection, $config);
        $this->identity = new BrowserIdentity(new AuthManager('session')->register('session', $guard), $this->sessions);
        $this->totp = new TotpProvider();
        $this->encrypter = new Encrypter(Key::generate());
        $this->replay = new InMemoryTokenStorage();
        $this->jwt = new JwtService(bin2hex(random_bytes(32)));
        $this->deletion = new AccountDeletion($connection, $passwords, $this->totp, $this->encrypter, $this->replay);
        $this->actions = new StarterAccountService($connection, $passwords, $config);
        $this->enrollment = new TotpEnrollment($connection, $passwords, $this->totp, $this->encrypter);
        $parser = new Parser();
        $views = new Renderer($parser, new Compiler($parser), new Loader($root . '/resources/views', $this->dir), false, $this->dir);
        $this->controller = new BrowserAccountDeletionController(
            $this->identity,
            $this->deletion,
            new InMemoryRateLimiter(),
            $views,
            new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        $this->session->save();
        foreach (new \FilesystemIterator($this->dir) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testBrowserRequiresVerifiedTrackedSessionCsrfAndExplicitConfirmation(): void
    {
        $credentials = ['password' => self::PASSWORD, 'confirm' => 'delete'];
        $request = $this->request()->withHeader('Authorization', 'Bearer ' . $this->accessToken())
            ->withCookieParams(['_ml_remember' => self::REMEMBER]);
        self::assertSame('/sign-in', $this->controller->form($request)->getHeaderLine('Location'));
        self::assertSame('/sign-in', $this->submit($credentials, $request)->getHeaderLine('Location'));
        $this->signIn();
        $page = $this->controller->form($this->request()->withHeader('X-Inertia', 'true'));
        self::assertSame(200, $page->getStatusCode());
        self::assertSame('private, no-store', $page->getHeaderLine('Cache-Control'));
        self::assertFalse($page->hasHeader('X-Inertia'));
        self::assertStringContainsString($this->session->token(), (string) $page->getBody());
        self::assertSame(419, $this->submit($credentials + ['_csrf' => 'invalid'])->getStatusCode());
        self::assertSame(419, $this->submit($credentials, $this->request()->withHeader('Origin', 'https://other.test'))->getStatusCode());
        self::assertSame(422, $this->submit(['password' => self::PASSWORD])->getStatusCode());
        self::assertSame(422, $this->submit(['password' => ['wrong'], 'confirm' => 'delete'])->getStatusCode());
        $wrong = $this->submit(['password' => 'wrong-password', 'confirm' => 'delete']);
        self::assertSame(422, $wrong->getStatusCode());
        self::assertStringNotContainsString('wrong-password', (string) $wrong->getBody());
        self::assertSame(422, $this->submit(['password' => self::PASSWORD . "\0", 'confirm' => 'delete'])->getStatusCode());
        self::assertSame(422, $this->submit(['password' => str_repeat('a', 73), 'confirm' => 'delete'])->getStatusCode());
        self::assertSame(429, $this->submit($credentials)->getStatusCode());
        $this->db->exec('UPDATE users SET email_verified_at = NULL WHERE id = 1');
        self::assertSame('/verify-email', $this->submit($credentials)->getHeaderLine('Location'));
        self::assertNotNull($this->users->findById(1));
    }

    public function testRechecksSessionVersionAndRevocationInsideTransaction(): void
    {
        $user = $this->signIn();
        $this->db->exec('UPDATE users SET token_version = 2 WHERE id = 1');
        self::assertFalse($this->deletion->delete($user, $this->session, self::PASSWORD, ''));
        $this->db->exec('UPDATE users SET token_version = 1 WHERE id = 1');
        $this->db->exec('UPDATE auth_browser_sessions SET expires_at = 0 WHERE user_id = 1');
        self::assertFalse($this->deletion->delete($user, $this->session, self::PASSWORD, ''));
        self::assertSame('/sign-in', $this->submit(['password' => self::PASSWORD, 'confirm' => 'delete'])->getHeaderLine('Location'));
        self::assertNotNull($this->users->findById(1));
    }

    public function testEnrolledUserCannotDeleteWithMissingRecoveryOrReplayedCode(): void
    {
        $secret = $this->totp->generateSecret();
        $this->db->prepare('UPDATE users SET two_factor_secret = ? WHERE id = 1')
            ->execute(['enc:v1:' . $this->encrypter->encryptString($secret)]);
        $this->signIn();
        $credentials = ['password' => self::PASSWORD, 'confirm' => 'delete'];
        self::assertSame(422, $this->submit($credentials)->getStatusCode());
        self::assertSame(422, $this->submit($credentials + ['code' => str_repeat('A', 32)])->getStatusCode());
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM auth_totp_recovery_codes WHERE user_id = 1')->fetchColumn());
        $step = intdiv(time(), 30);
        $generate = new \ReflectionMethod(TotpProvider::class, 'generateCode');
        $previous = $generate->invoke($this->totp, $secret, $step);
        $fresh = $generate->invoke($this->totp, $secret, $step + 1);
        self::assertTrue($this->replay->advanceTotpStep(1, $step));
        self::assertSame(422, $this->submit($credentials + ['code' => $previous])->getStatusCode());
        self::assertNotNull($this->users->findById(1));
        self::assertSame(303, $this->submit($credentials + ['code' => $fresh])->getStatusCode());
        self::assertNull($this->users->findById(1));
    }

    public function testDependencyFailureRollsBackAndSuccessfulRetryInvalidatesCredentials(): void
    {
        $user = $this->signIn();
        $otherSession = new InMemorySession();
        $otherGuard = new SessionGuard($otherSession, $this->users);
        $otherGuard->login($user);
        self::assertTrue($this->sessions->open($otherSession, $user, 'Fixture browser'));
        $otherUser = $this->users->findById(10);
        self::assertInstanceOf(User::class, $otherUser);
        self::assertTrue($this->sessions->open(new InMemorySession(), $otherUser, 'Unrelated browser'));
        $reset = $this->actions->issueForEmail(AccountAction::ResetPassword, 'member1@example.test');
        self::assertIsString($reset);
        // Old raw actions also belong to the account, regardless of old email/version.
        $this->db->exec("INSERT INTO auth_account_actions VALUES ('old', 'reset', '1:0:old-email', 0)");
        self::assertNotNull($this->actions->issue(AccountAction::ResetPassword, 10));
        $access = $this->request()->withHeader('Authorization', 'Bearer ' . $this->accessToken());
        $jwtGuard = new JwtGuard($this->jwt, $this->users);
        self::assertNotNull($jwtGuard->authenticate($access));
        $refresh = $this->jwt->issueRefreshToken(['sub' => '1', 'ver' => 1]);
        $credentials = ['password' => self::PASSWORD, 'confirm' => 'delete', 'user_id' => 10];
        $this->db->exec('INSERT INTO protected_content VALUES (1)');
        $id = $this->session->id;
        $csrf = $this->session->token();
        self::assertSame(409, $this->submit($credentials)->getStatusCode());
        self::assertSame($id, $this->session->id);
        self::assertSame($csrf, $this->session->token());
        $this->assertDependencyCounts([2, 3, 2, 2, 3, 2]);
        $this->db->exec('DELETE FROM protected_content');
        $response = $this->submit($credentials);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/sign-in', $response->getHeaderLine('Location'));
        self::assertNotSame($id, $this->session->id);
        self::assertNotSame($csrf, $this->session->token());
        $this->assertDependencyCounts([1, 1, 1, 1, 1, 1]);
        self::assertNotNull($this->users->findById(10));
        $otherGuard->reset();
        self::assertNull($otherGuard->authenticate($this->request()));
        self::assertNull($otherGuard->authenticate($this->request()->withCookieParams(['_ml_remember' => self::REMEMBER])));
        self::assertNull($jwtGuard->authenticate($access));
        self::assertFalse($this->actions->resetPassword($reset, self::PASSWORD));
        self::assertNull($this->actions->issue(AccountAction::ResetPassword, 1));
        self::assertNull($this->enrollment->begin(1, 1, self::PASSWORD));
        self::expectException(TokenInvalidException::class);
        new AuthService($this->users, new PasswordHasher(), $this->jwt)->refresh($refresh);
    }

    /** @param list<int> $counts */
    private function assertDependencyCounts(array $counts): void
    {
        $actual = [];
        foreach (['users', 'auth_account_actions', 'auth_totp_enrollments', 'auth_totp_recovery_codes', 'auth_browser_sessions', 'api_keys'] as $table) {
            $actual[] = $this->db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        self::assertSame($counts, $actual);
    }

    private function signIn(): User
    {
        $user = $this->users->findById(1);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue($this->identity->login($this->request(), $this->session, $user));
        return $user;
    }

    private function request(): ServerRequestInterface
    {
        return new ServerRequest(uri: self::ORIGIN . '/account/delete')->withAttribute('session', $this->session);
    }

    private function accessToken(): string
    {
        return $this->jwt->issueAccessToken(['sub' => '1', 'ver' => 1]);
    }

    /** @param array<string,mixed> $form */
    private function submit(array $form, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $post = ($request ?? $this->request())->withMethod('POST')->withParsedBody($form + ['_csrf' => $this->session->token()]);
        $handler = new readonly class ($this->controller) implements RequestHandlerInterface {
            public function __construct(private BrowserAccountDeletionController $controller)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->controller->delete($request);
            }
        };
        return new VerifyCsrfToken($this->session, self::ORIGIN)->process($post, $handler);
    }
}
