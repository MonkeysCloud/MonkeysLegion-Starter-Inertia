<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use MonkeysLegion\Auth\Contract\ChallengeReplayStoreInterface;
use MonkeysLegion\Auth\Contract\TotpReplayStoreInterface;
use MonkeysLegion\Auth\Service\PasswordHasher;
use MonkeysLegion\Auth\TwoFactor\TotpProvider;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Encryption\Encrypter;
use MonkeysLegion\Session\Contracts\SessionInterface;
use PDO;
use SensitiveParameter;

final readonly class AccountDeletion
{
    public function __construct(
        private ConnectionInterface $connection,
        private PasswordHasher $passwords,
        private TotpProvider $totp,
        private Encrypter $encrypter,
        private ChallengeReplayStoreInterface $replay,
    ) {
    }

    public function delete(
        User $user,
        SessionInterface $session,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $code,
    ): bool {
        if ($password === '' || strlen($password) > 72 || str_contains($password, "\0")) {
            return false;
        }
        return AccountTransaction::run(
            $this->connection->pdo(),
            function (PDO $db) use ($user, $session, $password, $code): bool {
                $id = $user->id;
                $version = $user->getTokenVersion();
                $account = AccountTransaction::lockUser($db, $id);
                $storedVersion = $account['token_version'] ?? null;
                $hash = $account['password_hash'] ?? null;
                if ($account === null || (!is_int($storedVersion) && !is_string($storedVersion))
                    || (int) $storedVersion !== $version || $account['email_verified_at'] === null
                    || !is_string($hash) || !$this->passwords->verify($password, $hash)
                ) {
                    return false;
                }

                // Recheck under a lock: a remote revocation could have raced the controller's auth check.
                $device = $db->prepare('SELECT id FROM auth_browser_sessions'
                    . ' WHERE session_digest = ? AND user_id = ? AND token_version = ? AND expires_at > ?'
                    . AccountTransaction::rowLock($db));
                $device->execute([BrowserSessions::digest($session), $id, $version, time()]);
                $active = $device->fetchColumn() !== false;
                $device->closeCursor();
                if (!$active) {
                    return false;
                }

                $secret = $account['two_factor_secret'];
                if ($secret !== null && (!is_string($secret) || !$this->verifyTotp($id, $secret, $code))) {
                    return false;
                }

                // Add application-specific dependencies here or via foreign-key cascades. A restrictive
                // foreign key must fail the operation, rather than leave the user partially deleted.
                StarterAccountService::deleteActionsFor($db, $id);
                $db->prepare('DELETE FROM auth_totp_enrollments WHERE user_id = ?')->execute([$id]);
                $db->prepare('DELETE FROM auth_totp_recovery_codes WHERE user_id = ?')->execute([$id]);
                $db->prepare('DELETE FROM auth_browser_sessions WHERE user_id = ?')->execute([$id]);
                $delete = $db->prepare('DELETE FROM users WHERE id = ?');
                $delete->execute([$id]);
                if ($delete->rowCount() !== 1) {
                    throw new \RuntimeException('Expected to delete exactly one account.');
                }
                return true;
            },
        );
    }

    private function verifyTotp(
        int $id,
        #[SensitiveParameter] string $stored,
        #[SensitiveParameter] string $code,
    ): bool {
        if (!$this->replay instanceof TotpReplayStoreInterface || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return false;
        }
        $secret = str_starts_with($stored, 'enc:v1:') ? $this->encrypter->decryptString(substr($stored, 7)) : $stored;
        $step = $this->totp->matchingStep($secret, $code);
        // Shared Auth replay state is outside SQL. A claimed step stays burned even on rollback.
        return $step !== null && $this->replay->advanceTotpStep($id, $step);
    }
}
