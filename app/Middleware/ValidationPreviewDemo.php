<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Dto\PreviewDemoRequest;
use App\Service\BrowserIdentity;
use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\Validation\DtoBinder;
use MonkeysLegion\Validation\Middleware\PrecognitiveValidationMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Route-local demo. Global session, CSRF and rate limiting run first. */
final readonly class ValidationPreviewDemo implements MiddlewareInterface
{
    public function __construct(
        private Config $config,
        private BrowserIdentity $identity,
        private DtoBinder $binder,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {
    }

    public function enabled(): bool
    {
        return $this->config->getBool('validation_preview_demo.enabled', false) === true;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Do not fall through to a write action when the demo is disabled.
        if (!$this->enabled()) {
            return Response::json(['message' => 'Validation preview demo is not enabled.'], 404);
        }

        $session = $request->getAttribute('session');
        $user = $session instanceof SessionInterface ? $this->identity->authenticate($request, $session) : null;
        if ($user === null) {
            return Response::json(['message' => 'Sign in to use the validation preview demo.'], 401);
        }
        if (!$user->isVerified) {
            return Response::json(['message' => 'Verify your account to use the validation preview demo.'], 403);
        }

        return new PrecognitiveValidationMiddleware(
            $this->binder,
            $this->responses,
            $this->streams,
            PreviewDemoRequest::class,
        )->process($request, $handler);
    }
}
