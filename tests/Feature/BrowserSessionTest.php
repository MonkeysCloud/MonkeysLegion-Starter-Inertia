<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controller\BrowserSessionController;
use App\Service\BrowserIdentity;
use App\Service\BrowserSessions;
use App\Entity\User;
use Laminas\Diactoros\ServerRequest;
use MonkeysLegion\Auth\Contract\UserProviderInterface;
use MonkeysLegion\Auth\Guard\AuthManager;
use MonkeysLegion\Auth\Guard\SessionGuard;
use MonkeysLegion\Auth\Service\AuthService;
use MonkeysLegion\Auth\Service\JwtService;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Http\Middleware\SessionCsrfMiddleware;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use PDO;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Session\Drivers\FileDriver;
use MonkeysLegion\Session\SessionManager;
use MonkeysLegion\Template\Compiler;
use MonkeysLegion\Template\Loader;
use MonkeysLegion\Template\Parser;
use MonkeysLegion\Template\Renderer;
use MonkeysLegion\Inertia\Inertia;
use MonkeysLegion\Vite\ViteManifest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class BrowserSessionTest extends TestCase
{
    use AssertsFixtureResponses;

    public function testSignInAndLogoutRotateSessionCsrfState(): void
    {
        if (!defined(JwtService::class . '::TYPE_ACCESS') || !class_exists(SessionCsrfMiddleware::class)) {
            self::markTestSkipped('Requires the local Auth and HTTP candidates.');
        }
        $dir = sys_get_temp_dir() . '/ml-inertia-browser-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        try {
            $session = new SessionManager(new FileDriver($dir));
            $session->start();
            $originalId = $session->getId();
            $csrf = $session->token();
            $user = new User();
            $user->email = 'member@example.test';
            $user->password_hash = password_hash('fixture-password', PASSWORD_BCRYPT, ['cost' => 4]);
            (new \ReflectionProperty($user, 'id'))->setValue($user, 1);
            $users = $this->createStub(UserProviderInterface::class);
            $users->method('findByEmail')->willReturn($user);
            $users->method('findById')->willReturn($user);
            $guard = new SessionGuard($session, $users);
            $parser = new Parser();
            $views = new Renderer($parser, new Compiler($parser), new Loader(dirname(__DIR__, 2) . '/resources/views', $dir), false, $dir);
            $auth = new AuthService($users, new PasswordHasher(algorithm: PASSWORD_BCRYPT, bcryptCost: 4), new JwtService(bin2hex(random_bytes(32))));
            $db = new PDO('sqlite::memory:');
            $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, token_version INT, email_verified_at TEXT)');
            $db->exec("INSERT INTO users VALUES (1, 1, '2026-01-01')");
            $db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/browser-sessions.sql'));
            $connection = $this->createStub(ConnectionInterface::class);
            $connection->method('pdo')->willReturn($db);
            $devices = new BrowserSessions($connection, new Config([]));
            $controller = new BrowserSessionController($auth, new BrowserIdentity(new AuthManager('session')->register('session', $guard), $devices), $views, new Inertia(), new ViteManifest(dirname(__DIR__, 2) . '/public/build/manifest.json'), $devices);
            $request = new ServerRequest()->withAttribute('session', $session);
            self::assertSame('/sign-in', $controller->account($request)->getHeaderLine('Location'));
            $page = $controller->form($request->withHeader('X-Inertia', 'true'));
            self::assertSame('true', $page->getHeaderLine('X-Inertia'));
            self::assertSame($csrf, self::inertiaProps($page)['csrf']);

            $submit = $request->withMethod('POST')->withParsedBody(['email' => $user->email, 'password' => 'fixture-password']);
            $middleware = new SessionCsrfMiddleware(sessionToken: static fn (): string => $session->token());
            $endpoint = new readonly class ($controller) implements RequestHandlerInterface {
                public function __construct(private BrowserSessionController $controller)
                {
                }
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return $this->controller->login($request);
                }
            };
            self::assertSame(419, $middleware->process($submit, $endpoint)->getStatusCode());
            $response = $middleware->process($submit->withHeader('X-CSRF-Token', $csrf), $endpoint);
            self::assertSame('/verify-email', $response->getHeaderLine('Location'));
            self::assertSame('/sign-in', $controller->account($request)->getHeaderLine('Location'));
            $user->markEmailVerified();
            self::assertSame(0, self::queryFixture($db, 'SELECT COUNT(*) FROM auth_browser_sessions')->fetchColumn());
            $response = $middleware->process($submit->withHeader('X-CSRF-Token', $csrf), $endpoint);
            self::assertSame(303, $response->getStatusCode());
            self::assertSame('/account', $response->getHeaderLine('Location'));
            self::assertNotSame($originalId, $session->getId());
            self::assertNotSame($csrf, $session->token());
            $inertiaRequest = $request->withHeader('X-Inertia', 'true');
            $account = $controller->account($inertiaRequest);
            self::assertSame(200, $account->getStatusCode());
            self::assertSame('private, no-store', $account->getHeaderLine('Cache-Control'));
            self::assertStringNotContainsString($session->id, (string) $account->getBody());
            self::assertStringNotContainsString(BrowserSessions::digest($session), (string) $account->getBody());
            $deviceProps = self::inertiaProps($account)['devices'] ?? null;
            self::assertIsArray($deviceProps);
            self::assertCount(1, $deviceProps);
            $device = $deviceProps[0] ?? null;
            self::assertIsArray($device);
            self::assertTrue($device['current']);
            $currentDevice = $device['id'] ?? null;
            self::assertIsString($currentDevice);

            $otherSession = new \MonkeysLegion\Auth\Storage\InMemorySession();
            $otherGuard = new SessionGuard($otherSession, $users);
            $otherIdentity = new BrowserIdentity(new AuthManager('session')->register('session', $otherGuard), $devices);
            $otherRequest = $inertiaRequest->withAttribute('session', $otherSession)->withHeader('User-Agent', 'Other browser fixture');
            self::assertTrue($otherIdentity->login($otherRequest, $otherSession, $user));
            self::assertSame($user, $otherIdentity->authenticate($otherRequest, $otherSession));
            $active = $devices->active($session, $user);
            self::assertCount(2, $active);
            $otherDevice = current(array_filter($active, static fn (array $device): bool => !$device['current']));
            self::assertNotFalse($otherDevice);
            self::assertSame('Other browser fixture', $otherDevice['label']);

            $foreignUser = clone $user;
            (new \ReflectionProperty($foreignUser, 'id'))->setValue($foreignUser, 2);
            $db->exec("INSERT INTO users VALUES (2, 1, '2026-01-01')");
            $foreignSession = new \MonkeysLegion\Auth\Storage\InMemorySession();
            self::assertTrue($devices->open($foreignSession, $foreignUser, 'Foreign browser fixture'));
            $foreignDevice = $devices->active($foreignSession, $foreignUser)[0]['id'];
            self::assertCount(2, $devices->active($session, $user));

            $revoke = $inertiaRequest->withMethod('POST');
            $revokeEndpoint = new readonly class ($controller) implements RequestHandlerInterface {
                public function __construct(private BrowserSessionController $controller)
                {
                }
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return $this->controller->revokeSession($request);
                }
            };
            $validRevoke = $revoke->withHeader('X-CSRF-Token', $session->token());
            self::assertSame(419, $middleware->process($revoke->withParsedBody(['device' => $otherDevice['id']]), $revokeEndpoint)->getStatusCode());
            foreach ([$currentDevice, $foreignDevice, ['invalid']] as $id) {
                self::assertSame(404, $middleware->process($validRevoke->withParsedBody(['device' => $id]), $revokeEndpoint)->getStatusCode());
            }
            $otherId = $otherSession->id;
            $revokeOther = $validRevoke->withParsedBody(['device' => $otherDevice['id']]);
            self::assertSame('/account', $middleware->process($revokeOther, $revokeEndpoint)->getHeaderLine('Location'));
            self::assertSame(404, $middleware->process($revokeOther, $revokeEndpoint)->getStatusCode());
            self::assertNull($otherIdentity->authenticate($otherRequest, $otherSession));
            self::assertNotSame($otherId, $otherSession->id);
            self::assertCount(1, $devices->active($session, $user));
            self::assertCount(1, $devices->active($foreignSession, $foreignUser));
            self::assertSame(200, $controller->account($inertiaRequest)->getStatusCode());

            self::assertTrue($otherIdentity->login($otherRequest, $otherSession, $user));
            $db->prepare('UPDATE auth_browser_sessions SET expires_at = 0 WHERE session_digest = ?')
                ->execute([BrowserSessions::digest($otherSession)]);
            self::assertCount(1, $devices->active($session, $user));
            self::assertNull($otherIdentity->authenticate($otherRequest, $otherSession));
            $user->email_verified_at = null;
            self::assertSame('/verify-email', $controller->account($request)->getHeaderLine('Location'));
            $controller->logout($request);
            self::assertSame('/sign-in', $controller->account($request)->getHeaderLine('Location'));
            $session->save();
        } finally {
            self::removeFixtureDirectory($dir);
        }
    }
}
