<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controller\Api\AccountActionController;
use App\Controller\BrowserSessionController;
use App\Service\BrowserIdentity;
use App\Service\BrowserSessions;
use MonkeysLegion\Auth\Contract\UserProviderInterface;
use MonkeysLegion\Auth\Guard\AuthManager;
use MonkeysLegion\Auth\Service\AuthService;
use MonkeysLegion\Auth\Service\JwtService;
use MonkeysLegion\Inertia\Inertia;
use MonkeysLegion\Vite\ViteManifest;
use App\Job\SendAccountActionJob;
use App\Service\StarterAccountService;
use Laminas\Diactoros\ServerRequest;
use MonkeysLegion\Auth\Contract\RateLimiterInterface;
use MonkeysLegion\Auth\Service\AccountAction;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Http\Middleware\SessionCsrfMiddleware;
use MonkeysLegion\Mail\Message;
use MonkeysLegion\Mail\TransportInterface;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Queue\Contracts\QueueDispatcherInterface;
use MonkeysLegion\Session\Drivers\FileDriver;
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

final class BrowserPasswordResetTest extends TestCase
{
    use AssertsFixtureResponses;

    public function testFormsProtectBothPostsAndUseThePrivateDeliveryAndSingleUseResetFlow(): void
    {
        if (!class_exists(AccountAction::class) || !class_exists(SessionCsrfMiddleware::class)
            || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Requires the local Auth and HTTP candidates and PDO SQLite.');
        }

        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE auth_account_actions (digest TEXT PRIMARY KEY, purpose TEXT, subject TEXT, expires_at INT)');
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, token_version INT, email_verified_at TEXT, password_hash TEXT, remember_token TEXT, updated_at TEXT)');
        $db->exec("INSERT INTO users (id, email, token_version, password_hash) VALUES (1, 'member@example.test', 1, 'original-hash')");
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($db);
        $jobs = [];
        $queue = $this->createMock(QueueDispatcherInterface::class);
        $queue->expects(self::exactly(2))->method('dispatch')->willReturnCallback(static function (SendAccountActionJob $job) use (&$jobs): void {
            $jobs[] = $job;
        });
        $limiter = $this->createStub(RateLimiterInterface::class);
        $limiter->method('attempt')->willReturn(true);
        $config = new Config([
            'app' => ['url' => 'https://example.test', 'key' => 'base64:' . base64_encode(random_bytes(32))],
            'queue' => ['default' => 'database'],
            'mail' => ['driver' => 'smtp', 'from' => ['address' => 'help@example.test']],
        ]);
        $accounts = new StarterAccountService($connection, new PasswordHasher(algorithm: PASSWORD_BCRYPT, bcryptCost: 4), $config);
        $actions = new AccountActionController($accounts, $queue, $limiter, $config);

        $dir = sys_get_temp_dir() . '/ml-inertia-password-reset-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        try {
            $session = new SessionManager(new FileDriver($dir));
            $session->start();
            $csrf = $session->token();
            $parser = new Parser();
            $renderer = new Renderer($parser, new Compiler($parser), new Loader(dirname(__DIR__, 2) . '/resources/views', $dir), false, $dir);
            $auth = new AuthService($this->createStub(UserProviderInterface::class), new PasswordHasher(), new JwtService(bin2hex(random_bytes(32))));
            $devices = new BrowserSessions($connection, $config);
            $controller = new BrowserSessionController(
                $auth,
                new BrowserIdentity(new AuthManager('session'), $devices),
                $renderer,
                new Inertia(),
                new ViteManifest($dir . '/manifest.json'),
                $devices,
                $actions
            );
            $middleware = new SessionCsrfMiddleware(sessionToken: static fn (): string => $session->token(), origin: 'https://example.test');
            $request = new ServerRequest()->withAttribute('session', $session)->withHeader('Host', 'untrusted.example.test')->withHeader('X-Inertia', 'true');
            $forgotForm = $controller->forgotPassword($request);
            self::assertSame('private, no-store', $forgotForm->getHeaderLine('Cache-Control'));
            $forgotProps = self::inertiaProps($forgotForm);
            self::assertSame('forgot-password', $forgotProps['screen']);
            self::assertSame($csrf, $forgotProps['csrf']);

            $post = $request->withMethod('POST')->withHeader('Origin', 'https://example.test');
            $send = self::handler($controller->forgotPassword(...));
            self::assertSame(419, $middleware->process($post->withParsedBody(['email' => 'member@example.test']), $send)->getStatusCode());
            $notices = [];
            foreach (['member@example.test', 'unknown@example.test'] as $email) {
                $response = $middleware->process($post->withParsedBody(['email' => $email, '_csrf' => $csrf]), $send);
                self::assertSame(303, $response->getStatusCode());
                self::assertSame('/forgot-password', $response->getHeaderLine('Location'));
                $notices[] = (string) $controller->forgotPassword($request)->getBody();
            }
            self::assertSame($notices[0], $notices[1]);
            self::assertStringContainsString('If the account is eligible, a reset link will be sent.', $notices[0]);
            $landing = $controller->resetPassword($request);
            $resetHtml = (string) $landing->getBody();
            $resetProps = self::inertiaProps($landing);
            self::assertSame('reset-password', $resetProps['screen']);
            self::assertSame($csrf, $resetProps['csrf']);
            self::assertArrayNotHasKey('token', $resetProps);
            self::assertSame('private, no-store', $landing->getHeaderLine('Cache-Control'));
            self::assertSame(0, (int) self::queryFixture($db, 'SELECT COUNT(*) FROM auth_account_actions')->fetchColumn());

            $token = null;
            $mail = $this->createMock(TransportInterface::class);
            $mail->expects(self::once())->method('send')->willReturnCallback(static function (Message $message) use (&$token): void {
                self::assertSame('member@example.test', $message->getTo());
                self::assertSame(1, preg_match('~href="https://example\.test/reset-password#token=(v1\.[0-9]+\.[a-f0-9]{64}\.[a-f0-9]{64})"~', $message->getContent(), $match));
                $token = $match[1] ?? null;
                self::assertIsString($token);
            });
            foreach ($jobs as $job) {
                $job->deliver($accounts, $mail, $config);
            }
            self::assertIsString($token);
            self::assertStringNotContainsString($token, $resetHtml);
            self::assertSame(1, (int) self::queryFixture($db, 'SELECT COUNT(*) FROM auth_account_actions')->fetchColumn());
            $reset = self::handler($controller->resetPassword(...));
            $password = 'New-fixture-password!';
            $body = ['token' => $token, 'password' => $password];
            self::assertSame(419, $middleware->process($post->withParsedBody($body), $reset)->getStatusCode());
            $wrongOrigin = $post->withHeader('Origin', 'https://untrusted.example.test');
            self::assertSame(419, $middleware->process($wrongOrigin->withParsedBody($body + ['_csrf' => $csrf]), $reset)->getStatusCode());
            self::assertSame('original-hash', self::queryFixture($db, 'SELECT password_hash FROM users')->fetchColumn());

            $response = $middleware->process($post->withParsedBody($body + ['_csrf' => $csrf]), $reset);
            self::assertSame(303, $response->getStatusCode());
            self::assertSame('/sign-in', $response->getHeaderLine('Location'));
            self::assertNotSame($csrf, $session->token());
            self::assertTrue(password_verify($password, (string) self::queryFixture($db, 'SELECT password_hash FROM users')->fetchColumn()));
            $replay = $middleware->process($post->withParsedBody($body + ['_csrf' => $session->token()]), $reset);
            self::assertSame(422, $replay->getStatusCode());
            self::assertStringNotContainsString($token, (string) $replay->getBody());
            self::assertStringNotContainsString($password, (string) $replay->getBody());
        } finally {
            self::removeFixtureDirectory($dir);
        }
    }

    private static function handler(\Closure $action): RequestHandlerInterface
    {
        return new readonly class ($action) implements RequestHandlerInterface {
            public function __construct(private \Closure $action)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->action)($request);
            }
        };
    }
}
