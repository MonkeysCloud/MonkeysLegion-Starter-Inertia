<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Service\DurablePasskeyVerifierFactory;
use LogicException;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Framework\Application;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\WebAuthn\DTO\PublicKeyCredentialSource;
use MonkeysLegion\WebAuthn\Enum\ChallengeCeremony;
use MonkeysLegion\WebAuthn\Enum\CoseAlgorithm;
use MonkeysLegion\WebAuthn\Enum\UserVerification;
use MonkeysLegion\WebAuthn\Exception\ChallengeExpiredException;
use MonkeysLegion\WebAuthn\Storage\PdoChallengeStorage;
use MonkeysLegion\WebAuthn\Storage\PdoCredentialRepository;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Runtime\PropertyHook;
use PHPUnit\Framework\TestCase;

final class DurablePasskeyVerifierFactoryTest extends TestCase
{
    private const string RP = 'login.example.test';
    private const string TENANT = 'live-test';

    public function testContainerResolvesTheFactoryWithFeatureOff(): void
    {
        $container = Application::create(basePath: dirname(__DIR__, 2))->boot();
        $factory = $container->get(DurablePasskeyVerifierFactory::class);
        self::assertInstanceOf(DurablePasskeyVerifierFactory::class, $factory);
        $this->expectExceptionMessage('Passkeys are disabled.');
        $factory->forSession($this->session('fixture'));
    }

    public function testRejectsUnstartedSession(): void
    {
        $this->expectExceptionMessage('Passkeys require a started server-side browser session.');
        new DurablePasskeyVerifierFactory($this->createStub(ConnectionInterface::class), self::config())
            ->forSession($this->session('fixture', false));
    }

    public function testRejectsAnOriginInsteadOfRpHostname(): void
    {
        $this->expectExceptionMessage('Passkeys require a canonical RP hostname');
        new DurablePasskeyVerifierFactory(
            $this->createStub(ConnectionInterface::class),
            self::config('https://login.example.test'),
        )->forSession($this->session('fixture'));
    }

    public function testRejectsTransactionRatherThanFallingBackToMemory(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->beginTransaction();
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('autocommit');
            $this->factory($pdo)->forSession($this->session('fixture'));
        } finally {
            $pdo->rollBack();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'MySQL' => ['mysql'];
    }

    #[DataProvider('drivers')]
    public function testSeparateConnectionsShareCredentialsAndScopeChallenges(string $driver): void
    {
        $path = null;
        if ($driver === 'sqlite') {
            $path = tempnam(sys_get_temp_dir(), 'ml-inertia-passkeys-');
            self::assertIsString($path);
            $dsn = 'sqlite:' . $path;
        } else {
            $dsn = getenv('WEBAUTHN_MYSQL_TEST_DSN');
            if ($dsn === false || !str_starts_with($dsn, 'mysql:')) {
                self::markTestSkipped('Set WEBAUTHN_MYSQL_TEST_DSN to an empty, disposable MySQL database.');
            }
        }
        $created = [];
        $first = null;
        try {
            $first = self::connect($dsn);
            $second = self::connect($dsn);
            $sqlDir = dirname(__DIR__, 2) . '/vendor/monkeyscloud/monkeyslegion-webauthn/resources/sql';
            foreach (['credentials', 'challenges'] as $kind) {
                $sql = file_get_contents("{$sqlDir}/{$driver}-{$kind}.sql");
                self::assertIsString($sql);
                $first->exec($sql);
                $created[] = $kind;
            }

            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            self::assertNotFalse($key);
            $details = openssl_pkey_get_details($key);
            self::assertIsArray($details);
            new PdoCredentialRepository($first, self::TENANT, self::RP)->register(new PublicKeyCredentialSource(
                credentialId: 'fixture-credential',
                publicKeyPem: $details['key'],
                algorithm: CoseAlgorithm::ES256,
                userHandle: 'fixture-owner',
            ));

            $browser = $this->session('fixture-browser-a');
            $options = $this->factory($first)->forSession($browser)
                ->generateAuthenticationOptions('fixture-owner', UserVerification::Required);
            $fresh = $this->factory($second)->forSession($this->session('fixture-browser-a'));
            self::assertSame(self::RP, $fresh->rp->id);
            self::assertSame(['fixture-credential'], $options->allowCredentials);
            self::assertSame('fixture-credential', $fresh->getCredentials('fixture-owner')[0]->credentialId);
            self::assertSame([], $fresh->getCredentials('other-owner'));
            $clientData = json_encode([
                'type' => 'webauthn.get',
                'challenge' => self::encode($options->challenge),
                'origin' => 'https://' . self::RP,
            ], JSON_THROW_ON_ERROR);
            $authenticatorData = hash('sha256', self::RP, true) . "\x05" . pack('N', 1);
            self::assertTrue(openssl_sign(
                $authenticatorData . hash('sha256', $clientData, true),
                $signature,
                $key,
                OPENSSL_ALGO_SHA256,
            ));
            $response = [
                'id' => self::encode('fixture-credential'),
                'clientDataJSON' => self::encode($clientData),
                'authenticatorData' => self::encode($authenticatorData),
                'signature' => self::encode($signature),
            ];
            $unrelated = $this->factory($second)->forSession($this->session('fixture-browser-b'));
            try {
                $unrelated->verifyAuthentication($response, 'fixture-owner', UserVerification::Required);
                self::fail('The assertion must not verify in a different browser session.');
            } catch (ChallengeExpiredException) {
                self::assertSame(0, $fresh->getCredentials('fixture-owner')[0]->signCount);
            }
            $verified = $fresh->verifyAuthentication($response, 'fixture-owner', UserVerification::Required);
            self::assertSame('fixture-owner', $verified->userHandle);
            $persisted = $this->factory($first)->forSession($browser)->getCredentials('fixture-owner');
            self::assertSame(1, $persisted[0]->signCount);
            $storage = new PdoChallengeStorage($first, self::TENANT, self::RP);
            self::assertFalse($storage->consume(
                hash('sha256', 'starter.inertia.passkeys:fixture-browser-a'),
                ChallengeCeremony::Authentication,
                'fixture-owner',
                $options->challenge,
            ));
        } finally {
            if ($first !== null) {
                foreach (array_reverse($created) as $kind) {
                    $first->exec('DROP TABLE webauthn_' . $kind);
                }
            }
            if (is_string($path)) {
                unlink($path);
            }
        }
    }

    private static function connect(string $dsn): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if (str_starts_with($dsn, 'mysql:')) {
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
        }
        return new PDO(
            $dsn,
            (string) getenv('WEBAUTHN_MYSQL_TEST_USER'),
            (string) getenv('WEBAUTHN_MYSQL_TEST_PASSWORD'),
            $options,
        );
    }

    private function factory(PDO $pdo): DurablePasskeyVerifierFactory
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($pdo);
        return new DurablePasskeyVerifierFactory($connection, self::config());
    }

    private function session(string $id, bool $started = true): SessionInterface
    {
        $session = $this->createStub(SessionInterface::class);
        $session->method(PropertyHook::get('id'))->willReturn($id);
        $session->method(PropertyHook::get('isStarted'))->willReturn($started);
        return $session;
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function config(string $rp = self::RP): Config
    {
        return new Config(['passkeys' => [
            'enabled' => true,
            'rp_id' => $rp,
            'rp_name' => 'Inertia',
            'tenant_id' => self::TENANT,
        ]]);
    }
}
