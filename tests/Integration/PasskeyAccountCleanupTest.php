<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Entity\User;
use App\Service\AccountDeletion;
use App\Service\BrowserSessions;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Auth\Storage\InMemoryTokenStorage;
use MonkeysLegion\Auth\TwoFactor\TotpProvider;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Encryption\Encrypter;
use MonkeysLegion\Encryption\Key\Key;
use MonkeysLegion\Framework\Auth\DatabaseUserProvider;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Session\Contracts\SessionInterface;
use MonkeysLegion\WebAuthn\DTO\PublicKeyCredentialSource;
use MonkeysLegion\WebAuthn\Enum\ChallengeCeremony;
use MonkeysLegion\WebAuthn\Enum\CoseAlgorithm;
use MonkeysLegion\WebAuthn\Storage\PdoChallengeStorage;
use MonkeysLegion\WebAuthn\Storage\PdoCredentialRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Runtime\PropertyHook;
use PHPUnit\Framework\TestCase;

final class PasskeyAccountCleanupTest extends TestCase
{
    private const string PASSWORD = 'fixture-password';
    private const string TENANT = 'live-test';
    private const string RP = 'login.example.test';
    private const string CONTEXT = 'fixture-browser-1';

    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'SQLite' => ['sqlite'];
        yield 'MySQL' => ['mysql'];
    }

    #[DataProvider('engines')]
    public function testAccountDeletionRemovesOnlyOwnerRowsAndRollsBackOnFailure(string $engine): void
    {
        $this->withDatabase($engine, function (PDO $db, PDO $observer): void {
            [$delete, $member, $session] = $this->deletionFixture($db);
            $handle = str_repeat("\x00\xff", 32);
            $otherHandle = str_repeat('b', 64);
            $scopes = [
                [1, self::TENANT, self::RP, $handle, 'member'],
                [1, 'old-tenant', 'old.example.test', $otherHandle, 'member-old-scope'],
                [10, self::TENANT, self::RP, $otherHandle, 'unrelated'],
                [10, 'other-tenant', self::RP, $handle, 'other-tenant'],
                [10, self::TENANT, 'other.example.test', $handle, 'other-rp'],
            ];
            foreach ($scopes as [$userId, $tenant, $rp, $userHandle, $credential]) {
                self::addOwner($db, $userId, $tenant, $rp, $userHandle);
                self::register($db, $tenant, $rp, $userHandle, $credential);
                self::store($db, $tenant, $rp, $userHandle, ChallengeCeremony::Registration);
                self::store($db, $tenant, $rp, $userHandle, ChallengeCeremony::Authentication);
            }
            $before = self::snapshot($observer);
            self::assertCount(5, $before['inertia_passkey_owners']);
            self::assertCount(5, $before['webauthn_credentials']);
            self::assertCount(10, $before['webauthn_challenges']);
            $challengeStore = new PdoChallengeStorage($db, self::TENANT, self::RP);
            self::assertConstraintFailure(static fn () => $challengeStore->store(
                self::CONTEXT,
                ChallengeCeremony::Authentication,
                null,
                str_repeat('d', 32),
            ));

            self::assertFalse($delete->delete($member, $session, 'wrong-password', ''));
            self::assertSame($before, self::snapshot($observer));

            // An unrelated application FK prevents deletion, including the passkey cascade.
            $db->exec('INSERT INTO cleanup_blocker (user_id) VALUES (1)');
            self::assertConstraintFailure(static fn () => $delete->delete($member, $session, self::PASSWORD, ''));
            self::assertFalse($db->inTransaction());
            self::assertSame($before, self::snapshot($observer));

            $db->exec('DELETE FROM cleanup_blocker');
            self::assertTrue($delete->delete($member, $session, self::PASSWORD, ''));
            $after = self::snapshot($observer);
            self::assertCount(3, $after['inertia_passkey_owners']);
            self::assertCount(3, $after['webauthn_credentials']);
            self::assertCount(6, $after['webauthn_challenges']);
            self::assertSame([], $after['auth_browser_sessions']);
            self::assertSame([10], array_column($after['users'], 'id'));
            self::assertSame([10, 10, 10], array_column($after['inertia_passkey_owners'], 'user_id'));

            foreach ($scopes as [$userId, $tenant, $rp, $userHandle, $credential]) {
                $repository = new PdoCredentialRepository($observer, $tenant, $rp);
                $stored = $repository->findById($credential);
                if ($userId === 1) {
                    self::assertNull($stored);
                    foreach (ChallengeCeremony::cases() as $ceremony) {
                        self::assertFalse(self::consume($observer, $tenant, $rp, $userHandle, $ceremony));
                    }
                } else {
                    self::assertSame($userHandle, $stored?->source->userHandle);
                    foreach (ChallengeCeremony::cases() as $ceremony) {
                        self::assertTrue(self::consume($observer, $tenant, $rp, $userHandle, $ceremony));
                    }
                }
            }
        });
    }

    #[DataProvider('engines')]
    public function testConcurrentWritesCannotLeavePasskeyRowsAfterDeletion(string $engine): void
    {
        $this->withDatabase($engine, static function (PDO $db, PDO $writer, string $dsn) use ($engine): void {
            $handle = str_repeat('a', 64);
            self::addOwner($db, 1, self::TENANT, self::RP, $handle);
            self::register($writer, self::TENANT, self::RP, $handle, 'insert-before-deletion');
            self::store($writer, self::TENANT, self::RP, $handle, ChallengeCeremony::Registration);

            $writes = [
                static fn (PDO $connection) => self::addOwner($connection, 1, 'second-tenant', self::RP, $handle),
                static fn (PDO $connection) => self::register($connection, self::TENANT, self::RP, $handle, 'late-credential'),
                static fn (PDO $connection) => self::store($connection, self::TENANT, self::RP, $handle, ChallengeCeremony::Registration),
            ];
            $before = self::snapshot($db);
            // Pause the same parent DELETE that AccountDeletion uses before committing it.
            $db->beginTransaction();
            try {
                self::assertSame(1, $db->exec('DELETE FROM users WHERE id = 1'));
                foreach (['inertia_passkey_owners', 'webauthn_credentials', 'webauthn_challenges'] as $table) {
                    self::assertSame(0, (int) self::query($db, 'SELECT COUNT(*) FROM ' . $table)->fetchColumn());
                }
                foreach ($writes as $write) {
                    try {
                        // Use disposable contenders so failed writes cannot retain a read lock on the observer.
                        $write(self::connect($dsn, $engine));
                        self::fail('A concurrent passkey write must wait on the uncommitted deletion.');
                    } catch (PDOException $error) {
                        self::assertSame($engine === 'sqlite' ? 5 : 1205, $error->errorInfo[1] ?? null);
                        unset($error);
                    }
                }
            } finally {
                $db->rollBack();
            }
            self::assertSame($before, self::snapshot($writer));

            self::assertSame(1, $db->exec('DELETE FROM users WHERE id = 1'));
            foreach ($writes as $write) {
                self::assertConstraintFailure(static fn () => $write($writer));
            }
            foreach (['inertia_passkey_owners', 'webauthn_credentials', 'webauthn_challenges'] as $table) {
                self::assertSame(0, (int) self::query($writer, 'SELECT COUNT(*) FROM ' . $table)->fetchColumn());
            }
        });
    }

    /** @return array{AccountDeletion, User, SessionInterface} */
    private function deletionFixture(PDO $db): array
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($db);
        $session = $this->createStub(SessionInterface::class);
        $session->method(PropertyHook::get('id'))->willReturn(self::CONTEXT);
        $session->method(PropertyHook::get('isStarted'))->willReturn(true);
        $user = new DatabaseUserProvider($connection, passwordColumn: 'password_hash')->findById(1);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue(new BrowserSessions($connection, new Config([]))->open($session, $user, 'Fixture browser'));
        return [new AccountDeletion(
            $connection,
            new PasswordHasher(algorithm: PASSWORD_BCRYPT, bcryptCost: 4),
            new TotpProvider(),
            new Encrypter(Key::fromRaw(random_bytes(32))),
            new InMemoryTokenStorage(),
        ), $user, $session];
    }

    /** @param callable(PDO, PDO, string): void $test */
    private function withDatabase(string $engine, callable $test): void
    {
        $path = null;
        if ($engine === 'sqlite') {
            $path = tempnam(sys_get_temp_dir(), 'ml-live-cleanup-');
            self::assertIsString($path);
            $dsn = 'sqlite:' . $path;
        } else {
            $dsn = getenv('WEBAUTHN_MYSQL_TEST_DSN');
            if ($dsn === false || !str_starts_with($dsn, 'mysql:')) {
                self::markTestSkipped('Set WEBAUTHN_MYSQL_TEST_DSN to an empty, disposable MySQL database.');
            }
        }
        $ready = false;
        $db = null;
        try {
            $db = self::connect($dsn, $engine);
            $observer = self::connect($dsn, $engine);
            if ($engine === 'mysql') {
                self::assertSame([], self::query($db, 'SHOW TABLES')->fetchAll(), 'MySQL test database must be empty.');
            }
            $ready = true;
            $id = $engine === 'mysql' ? 'BIGINT UNSIGNED' : 'INTEGER';
            $tableOptions = $engine === 'mysql' ? ' ENGINE=InnoDB' : '';
            $db->exec("CREATE TABLE users (id {$id} PRIMARY KEY, email VARCHAR(255), password_hash VARCHAR(255),"
                . ' token_version INTEGER, email_verified_at VARCHAR(32), two_factor_secret VARCHAR(255))'
                . $tableOptions);
            $db->exec("CREATE TABLE cleanup_blocker (user_id {$id} NOT NULL,"
                . " FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT){$tableOptions}");
            $schemas = [
                'database/migrations/browser-sessions.sql',
                'database/migrations/totp-enrollment.sql',
                'vendor/monkeyscloud/monkeyslegion-auth/migrations/account-actions.sql',
                "database/optional/passkey-ownership/{$engine}.sql",
            ];
            foreach ($schemas as $file) {
                $sql = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
                self::assertIsString($sql);
                foreach (explode(';', $sql) as $statement) {
                    if (trim($statement) !== '') {
                        $db->exec($statement);
                    }
                }
            }
            $insert = $db->prepare('INSERT INTO users VALUES (?, ?, ?, 1, ?, NULL)');
            foreach ([1, 10] as $userId) {
                $insert->execute([
                    $userId,
                    "fixture-{$userId}@example.test",
                    password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
                    '2026-01-01 00:00:00',
                ]);
            }
            $test($db, $observer, $dsn);
        } finally {
            if ($ready && $engine === 'mysql' && $db !== null) {
                $db->exec('DROP TABLE IF EXISTS webauthn_challenges, webauthn_credentials, inertia_passkey_owners,'
                    . ' cleanup_blocker, auth_browser_sessions, auth_totp_recovery_codes, auth_totp_enrollments,'
                    . ' auth_account_actions, users');
            }
            unset($observer, $db);
            if ($path !== null) {
                unlink($path);
            }
        }
    }

    private static function connect(string $dsn, string $engine): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($engine === 'mysql') {
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
        }
        $db = new PDO(
            $dsn,
            $engine === 'mysql' ? (string) getenv('WEBAUTHN_MYSQL_TEST_USER') : null,
            $engine === 'mysql' ? (string) getenv('WEBAUTHN_MYSQL_TEST_PASSWORD') : null,
            $options,
        );
        if ($engine === 'mysql') {
            $db->exec('SET SESSION foreign_key_checks = 1, SESSION innodb_lock_wait_timeout = 1');
        } else {
            $db->exec('PRAGMA foreign_keys = ON');
            $db->exec('PRAGMA busy_timeout = 0');
        }
        return $db;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function snapshot(PDO $db): array
    {
        $ordering = [
            'users' => 'id',
            'auth_browser_sessions' => 'id',
            'inertia_passkey_owners' => 'user_id, tenant_id, rp_id',
            'webauthn_credentials' => 'tenant_id, rp_id, credential_id',
            'webauthn_challenges' => 'tenant_id, rp_id, context_id, ceremony, user_handle, challenge_digest',
        ];
        $rows = [];
        foreach ($ordering as $table => $order) {
            $rows[$table] = array_values(self::query($db, "SELECT * FROM {$table} ORDER BY {$order}")
                ->fetchAll(PDO::FETCH_ASSOC));
        }
        return $rows;
    }

    private static function query(PDO $db, string $sql): PDOStatement
    {
        $statement = $db->query($sql);
        self::assertInstanceOf(PDOStatement::class, $statement);
        return $statement;
    }

    private static function addOwner(PDO $db, int $id, string $tenant, string $rp, string $handle): void
    {
        $db->prepare('INSERT INTO inertia_passkey_owners VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $tenant, $rp, $handle, base64_encode($handle)]);
    }

    private static function register(PDO $db, string $tenant, string $rp, string $handle, string $id): void
    {
        // Storage-only fixture. This test does not make or verify WebAuthn assertions.
        new PdoCredentialRepository($db, $tenant, $rp)->register(new PublicKeyCredentialSource(
            credentialId: $id,
            publicKeyPem: 'fixture-public-key',
            algorithm: CoseAlgorithm::ES256,
            userHandle: $handle,
        ));
    }

    private static function store(
        PDO $db,
        string $tenant,
        string $rp,
        string $handle,
        ChallengeCeremony $ceremony,
    ): void {
        new PdoChallengeStorage($db, $tenant, $rp)
            ->store(self::CONTEXT, $ceremony, $handle, str_repeat('c', 32), ttl: 3600);
    }

    private static function consume(
        PDO $db,
        string $tenant,
        string $rp,
        string $handle,
        ChallengeCeremony $ceremony,
    ): bool {
        return new PdoChallengeStorage($db, $tenant, $rp)
            ->consume(self::CONTEXT, $ceremony, $handle, str_repeat('c', 32));
    }

    private static function assertConstraintFailure(callable $operation): void
    {
        try {
            $operation();
            self::fail('The database must reject the write under its ownership constraints.');
        } catch (PDOException $error) {
            self::assertSame('23000', $error->errorInfo[0] ?? null);
        }
    }
}
