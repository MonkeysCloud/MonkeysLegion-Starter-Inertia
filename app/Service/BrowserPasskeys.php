<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Mlc\Config;
use PDO;

final readonly class BrowserPasskeys
{
    public function __construct(
        private ConnectionInterface $connection,
        private Config $config,
        private PasswordHasher $passwords,
    ) {
    }

    public function enabled(): bool
    {
        return $this->config->getBool('passkeys.enabled', false) === true;
    }

    /**
     * First release: passkeys are an alternate primary factor only for accounts without TOTP.
     *
     * @phpstan-assert-if-true =User $user
     */
    public function eligible(?User $user): bool
    {
        return $user !== null && $user->isVerified && !$user->hasTwoFactorEnabled();
    }

    public function proof(User $user, #[\SensitiveParameter] mixed $password): bool
    {
        return $this->eligible($user) && is_string($password) && $password !== '' && strlen($password) <= 72
            && !str_contains($password, "\0") && $this->passwords->verify($password, $user->password_hash);
    }

    public function handle(User $user): ?string
    {
        $stmt = $this->db()->prepare('SELECT raw_handle FROM inertia_passkey_owners WHERE user_id = ? AND tenant_id = ? AND rp_id = ?');
        $stmt->execute([$user->id, ...$this->scope()]);
        $handle = $stmt->fetchColumn();
        $stmt->closeCursor();
        return is_string($handle) ? $handle : null;
    }

    public function provision(User $user): ?string
    {
        return AccountTransaction::run($this->db(), function (PDO $db) use ($user): ?string {
            if (!self::current(AccountTransaction::lockUser($db, $user->id), $user)) {
                return null;
            }
            $handle = $this->handle($user);
            if ($handle === null) {
                $handle = bin2hex(random_bytes(32));
                $db->prepare('INSERT INTO inertia_passkey_owners (user_id, tenant_id, rp_id, raw_handle, encoded_handle)'
                    . ' VALUES (?, ?, ?, ?, ?)')->execute([$user->id, ...$this->scope(), $handle, base64_encode($handle)]);
            }
            return $handle;
        });
    }

    public function remove(User $user, string $credential): bool
    {
        return AccountTransaction::run($this->db(), function (PDO $db) use ($user, $credential): bool {
            if (!self::current(AccountTransaction::lockUser($db, $user->id), $user)) {
                return false;
            }
            $handle = $this->handle($user);
            if ($handle === null) {
                return false;
            }
            $stmt = $db->prepare('DELETE FROM webauthn_credentials WHERE tenant_id = ? AND rp_id = ? AND credential_id = ? AND user_handle = ?');
            $stmt->execute([...$this->scope(), base64_encode($credential), base64_encode($handle)]);
            return $stmt->rowCount() === 1;
        });
    }

    /**
     * Recheck the factor under the same account lock used when opening the new session.
     *
     * @return \Closure(PDO, array<string, mixed>): bool
     */
    public function loginCheck(User $user, string $credential, string $handle): \Closure
    {
        return function (PDO $db, array $row) use ($user, $credential, $handle): bool {
            if (!self::current($row, $user)) {
                return false;
            }
            $stmt = $db->prepare('SELECT 1 FROM webauthn_credentials WHERE tenant_id = ? AND rp_id = ? AND credential_id = ? AND user_handle = ?');
            $stmt->execute([...$this->scope(), base64_encode($credential), base64_encode($handle)]);
            $exists = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();
            return $exists;
        };
    }

    public function purgeExpired(): void
    {
        $db = $this->db();
        $db->prepare('DELETE FROM webauthn_challenges WHERE tenant_id = ? AND rp_id = ? AND expires_at <= ?')
            ->execute([...$this->scope(), time()]);
    }

    /** @param array<string, mixed>|null $row */
    private static function current(?array $row, User $user): bool
    {
        $version = $row['token_version'] ?? null;
        return $row !== null && $row['email_verified_at'] !== null && $row['two_factor_secret'] === null
            && (is_int($version) || is_string($version)) && (int) $version === $user->getTokenVersion();
    }

    private function db(): PDO
    {
        $db = $this->connection->pdo();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && !$db->inTransaction()) {
            $db->exec('PRAGMA foreign_keys = ON');
        }
        return $db;
    }

    /** @return array{?string, ?string} */
    private function scope(): array
    {
        return [$this->config->getString('passkeys.tenant_id'), $this->config->getString('passkeys.rp_id')];
    }
}
