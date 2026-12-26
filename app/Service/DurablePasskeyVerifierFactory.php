<?php

declare(strict_types=1);

namespace App\Service;

use LogicException;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\WebAuthn\Contract\VerifierCredentialRepositoryInterface;
use MonkeysLegion\WebAuthn\DTO\RelyingParty;
use MonkeysLegion\WebAuthn\Service\WebAuthnService;
use MonkeysLegion\WebAuthn\Storage\PdoChallengeStorage;
use MonkeysLegion\WebAuthn\Storage\PdoCredentialRepository;
use PDO;

/** Creates a verifier for one started browser session; never cache the verifier across requests. */
final readonly class DurablePasskeyVerifierFactory
{
    public function __construct(private ConnectionInterface $connection, private Config $config)
    {
    }

    public function origin(): string
    {
        $rp = $this->config->getString('passkeys.rp_id') ?? '';
        $origin = $this->config->getString('passkeys.origin') ?: 'https://' . $rp;
        $port = parse_url($origin, PHP_URL_PORT);
        if ($origin !== 'https://' . $rp && (!is_int($port) || $port < 1 || $port === 443
            || $origin !== 'https://' . $rp . ':' . $port)) {
            throw new LogicException('Passkeys require an exact HTTPS origin for this RP.');
        }
        return $origin;
    }

    public function forSession(SessionInterface $session): WebAuthnService
    {
        if ($this->config->getBool('passkeys.enabled', false) !== true) {
            throw new LogicException('Passkeys are disabled.');
        }
        if (!$session->isStarted || $session->id === '') {
            throw new LogicException('Passkeys require a started server-side browser session.');
        }

        $rpId = $this->config->getString('passkeys.rp_id') ?? '';
        $rpName = trim($this->config->getString('passkeys.rp_name') ?? '');
        $tenant = $this->config->getString('passkeys.tenant_id') ?? '';
        if (
            $rpId === '' || strtolower($rpId) !== $rpId || str_ends_with($rpId, '.')
            || !filter_var($rpId, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || filter_var($rpId, FILTER_VALIDATE_IP) || $rpName === '' || $tenant === '' || strlen($tenant) > 255
        ) {
            throw new LogicException('Passkeys require a canonical RP hostname, display name, and deployment scope.');
        }
        if (!class_exists(WebAuthnService::class) || !interface_exists(VerifierCredentialRepositoryInterface::class)) {
            throw new LogicException('The durable WebAuthn verifier is not installed.');
        }

        $pdo = $this->connection->pdo();
        if (!in_array($pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'sqlite'], true)) {
            throw new LogicException('Passkeys require a SQLite or MySQL connection.');
        }
        $credentials = new PdoCredentialRepository($pdo, $tenant, $rpId);
        $credentials->requireAutocommit();

        return new WebAuthnService(
            rp: new RelyingParty($rpId, $rpName),
            credentials: $credentials,
            challenges: new PdoChallengeStorage($pdo, $tenant, $rpId),
            allowedOrigins: [$this->origin()],
            challengeContext: hash('sha256', 'starter.inertia.passkeys:' . $session->id),
        );
    }
}
