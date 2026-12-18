<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controller\BrowserSessionController;
use App\Entity\User;
use Laminas\Diactoros\ServerRequest;
use MonkeysLegion\Auth\Contract\UserProviderInterface;
use MonkeysLegion\Auth\Guard\AuthManager;
use MonkeysLegion\Auth\Guard\SessionGuard;
use MonkeysLegion\Auth\Service\AuthService;
use MonkeysLegion\Auth\Service\JwtService;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Http\Middleware\SessionCsrfMiddleware;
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
            $controller = new BrowserSessionController($auth, new AuthManager('session')->register('session', $guard), $views, new Inertia(), new ViteManifest(dirname(__DIR__, 2) . '/public/build/manifest.json'));
            $request = new ServerRequest()->withAttribute('session', $session);
            self::assertSame('/sign-in', $controller->account($request)->getHeaderLine('Location'));
            $page = $controller->form($request->withHeader('X-Inertia', 'true'));
            self::assertSame('true', $page->getHeaderLine('X-Inertia'));
            self::assertSame($csrf, json_decode((string) $page->getBody(), true, flags: JSON_THROW_ON_ERROR)['props']['csrf']);

            $submit = $request->withMethod('POST')->withParsedBody(['email' => $user->email, 'password' => 'fixture-password']);
            $middleware = new SessionCsrfMiddleware(sessionToken: static fn (): string => $session->token());
            $endpoint = new readonly class ($controller) implements RequestHandlerInterface {
                public function __construct(private BrowserSessionController $controller) {}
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
            $response = $middleware->process($submit->withHeader('X-CSRF-Token', $csrf), $endpoint);
            self::assertSame(303, $response->getStatusCode());
            self::assertSame('/account', $response->getHeaderLine('Location'));
            self::assertNotSame($originalId, $session->getId());
            self::assertNotSame($csrf, $session->token());
            self::assertSame(200, $controller->account($request)->getStatusCode());
            $user->email_verified_at = null;
            self::assertSame('/verify-email', $controller->account($request)->getHeaderLine('Location'));
            $controller->logout($request);
            self::assertSame('/sign-in', $controller->account($request)->getHeaderLine('Location'));
            $session->save();
        } finally {
            foreach (new \FilesystemIterator($dir) as $file) {
                unlink($file->getPathname());
            }
            rmdir($dir);
        }
    }
}
