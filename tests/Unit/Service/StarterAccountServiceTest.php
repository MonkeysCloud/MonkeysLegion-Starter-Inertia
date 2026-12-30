<?php

declare(strict_types=1);

namespace Tests\Unit\Service;

use App\Service\SignedPasswordReset;
use App\Service\StarterAccountService;
use Laminas\Diactoros\ServerRequest;
use MonkeysLegion\Auth\Guard\SessionGuard;
use MonkeysLegion\Auth\Storage\InMemorySession;
use MonkeysLegion\Framework\Auth\DatabaseUserProvider;
use MonkeysLegion\Auth\Service\AccountAction;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Mlc\Config;
use PDO;
use PHPUnit\Framework\TestCase;

final class StarterAccountServiceTest extends TestCase
{
    public function testChangedEmailCannotBeVerifiedWithAnEarlierCredential(): void
    {
        [$db, $service] = $this->fixture();
        $old = $service->issue(AccountAction::VerifyEmail, 1);
        self::assertIsString($old);
        $db->exec("UPDATE users SET email = 'changed@example.test', token_version = 2 WHERE id = 1");
        self::assertFalse($service->verifyEmail($old));
        self::assertNull(self::fetchColumn($db, 'SELECT email_verified_at FROM users'));
        $current = $service->issue(AccountAction::VerifyEmail, 1);
        self::assertIsString($current);
        self::assertTrue($service->verifyEmail($current));
        self::assertNull($service->issue(AccountAction::VerifyEmail, 1));
    }

    public function testPasswordResetChangesHashAndInvalidatesOtherCredentialsForThatVersion(): void
    {
        [$db, $service] = $this->fixture();
        $one = $service->issue(AccountAction::ResetPassword, 1);
        $two = $service->issue(AccountAction::ResetPassword, 1);
        self::assertIsString($one);
        self::assertIsString($two);
        $password = 'Fixture-' . bin2hex(random_bytes(12)) . '!';
        self::assertTrue($service->resetPassword($one, $password));
        self::assertFalse($service->resetPassword($two, 'Ignored-' . bin2hex(random_bytes(12)) . '!'));
        $hash = self::fetchColumn($db, 'SELECT password_hash FROM users');
        self::assertIsString($hash);
        self::assertTrue(password_verify($password, $hash));
        self::assertSame(2, self::fetchColumn($db, 'SELECT token_version FROM users'));
        self::assertNull(self::fetchColumn($db, 'SELECT remember_token FROM users'));
    }

    public function testSignedResetDoesNotDowngradeAndConsumesOnlyOnce(): void
    {
        $config = new Config(['app' => ['key' => 'base64:' . base64_encode(str_repeat('k', 32))]]);
        [$db, $service] = $this->fixture($config);
        $action = AccountAction::ResetPassword;
        $email = 'original@example.test';
        $signed = $service->issueForEmail($action, $email);
        $sibling = $service->issueForEmail($action, $email);
        self::assertIsString($signed);
        self::assertIsString($sibling);
        [, , $raw] = explode('.', $signed);
        $password = 'Test-only-password!';

        self::assertFalse($service->resetPassword($raw, $password));
        $tampered = substr($signed, 0, -1) . ($signed[-1] === '0' ? '1' : '0');
        self::assertFalse($service->resetPassword($tampered, $password));
        $signer = SignedPasswordReset::fromConfig($config);
        self::assertNotNull($signer);
        self::assertFalse($service->resetPassword($signer->sign($raw, time() - 1), $password));
        self::assertFalse($service->verifyEmail($signed));
        self::assertSame(2, self::fetchColumn($db, 'SELECT COUNT(*) FROM auth_account_actions'));

        self::assertTrue($service->resetPassword($signed, $password));
        self::assertFalse($service->resetPassword($signed, 'Other-test-password!'));
        self::assertFalse($service->resetPassword($sibling, 'Other-test-password!'));
        $hash = self::fetchColumn($db, 'SELECT password_hash FROM users');
        self::assertIsString($hash);
        self::assertTrue(password_verify($password, $hash));
        self::assertSame(2, self::fetchColumn($db, 'SELECT token_version FROM users'));
        self::assertNull(self::fetchColumn($db, 'SELECT remember_token FROM users'));
    }

    public function testDatabaseExpiryStillAppliesToSignedCredential(): void
    {
        [$db, $service] = $this->fixture(new Config(['app' => ['key' => base64_encode(str_repeat('k', 32))]]));
        $signed = $service->issueForEmail(AccountAction::ResetPassword, 'original@example.test');
        self::assertIsString($signed);
        $db->exec('UPDATE auth_account_actions SET expires_at = 1');
        self::assertFalse($service->resetPassword($signed, 'Test-only-password!'));
        self::assertSame(1, self::fetchColumn($db, 'SELECT token_version FROM users'));
    }

    public function testResetInvalidatesExistingSessionAndRememberCookieAtTheGuard(): void
    {
        [$db, $service] = $this->fixture();
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($db);
        $users = new DatabaseUserProvider($connection);
        $session = new InMemorySession();
        $guard = new SessionGuard($session, $users);
        $user = $users->findById(1);
        self::assertNotNull($user);
        $guard->login($user, true);
        $remember = $guard->pullRememberCookieValue();
        self::assertIsString($remember);
        self::assertNotSame('', $remember);
        $guard->reset();
        self::assertNotNull($guard->authenticate(new ServerRequest()));

        $token = $service->issue(AccountAction::ResetPassword, 1);
        self::assertIsString($token);
        self::assertTrue($service->resetPassword($token, 'Fixture-' . bin2hex(random_bytes(12)) . '!'));
        $guard->reset();
        self::assertNull($guard->authenticate(new ServerRequest()->withCookieParams(['_ml_remember' => $remember])));
        self::assertFalse($session->has('_ml_auth_id'));
    }

    private static function fetchColumn(PDO $db, string $sql): mixed
    {
        $statement = $db->query($sql);
        self::assertNotFalse($statement);
        $value = $statement->fetchColumn();
        self::assertNotFalse($value, 'Expected a row for: ' . $sql);

        return $value;
    }

    /** @return array{PDO, StarterAccountService} */
    private function fixture(?Config $config = null): array
    {
        if (!class_exists(AccountAction::class) || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The Phase 3 Auth candidate and PDO SQLite are required.');
        }
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE auth_account_actions (digest TEXT PRIMARY KEY, purpose TEXT, subject TEXT, expires_at INT)');
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, token_version INT, email_verified_at TEXT, password_hash TEXT, remember_token TEXT, updated_at TEXT)');
        $db->exec("INSERT INTO users (id, email, token_version, remember_token, password_hash, updated_at) VALUES (1, 'original@example.test', 1, 'stored-fixture-digest', 'initial-hash', '2026-12-16 00:00:00')");
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('pdo')->willReturn($db);
        return [$db, new StarterAccountService(
            $connection,
            new PasswordHasher(algorithm: PASSWORD_BCRYPT, bcryptCost: 4),
            $config ?? new Config([]),
        )];
    }
}
