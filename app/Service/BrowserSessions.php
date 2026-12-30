<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Mlc\Config;
use MonkeysLegion\Session\Contracts\SessionInterface;
use PDO;

final readonly class BrowserSessions
{
    public function __construct(private ConnectionInterface $connection, private Config $config)
    {
    }

    public static function digest(SessionInterface $session): string
    {
        return hash('sha256', $session->id);
    }

    /** @param (\Closure(PDO, array<string, mixed>): bool)|null $check */
    public function open(SessionInterface $session, User $user, string $agent, ?\Closure $check = null): bool
    {
        $label = trim((string) preg_replace('/[^\x20-\x7e]/', ' ', substr($agent, 0, 200)));
        return AccountTransaction::run($this->connection->pdo(), function (PDO $db) use ($session, $user, $label, $check): bool {
            $account = AccountTransaction::lockUser($db, $user->id);
            $version = $account['token_version'] ?? null;
            if ($account === null || $account['email_verified_at'] === null
                || (!is_int($version) && !is_string($version)) || (int) $version !== $user->getTokenVersion()
                || ($check !== null && !$check($db, $account))) {
                return false;
            }
            $now = time();
            $db->prepare('DELETE FROM auth_browser_sessions WHERE user_id = ? AND (expires_at <= ? OR token_version <> ?)')
                ->execute([$user->id, $now, $user->getTokenVersion()]);
            $db->prepare('INSERT INTO auth_browser_sessions '
                . '(id, session_digest, user_id, token_version, user_agent, last_seen_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([bin2hex(random_bytes(16)), self::digest($session), $user->id, $user->getTokenVersion(),
                    $label !== '' ? $label : 'Unknown browser', $now, $this->expiresAt($now)]);
            return true;
        });
    }

    public function touch(SessionInterface $session, User $user): bool
    {
        $now = time();
        $params = [self::digest($session), $user->id, $user->getTokenVersion(), $now];
        $db = $this->connection->pdo();
        $active = ' WHERE session_digest = ? AND user_id = ? AND token_version = ? AND expires_at > ?';
        $db->prepare('UPDATE auth_browser_sessions SET last_seen_at = ?, expires_at = ?' . $active . ' AND last_seen_at < ?')
            ->execute([$now, $this->expiresAt($now), ...$params, $now]);
        $stmt = $db->prepare('SELECT id FROM auth_browser_sessions' . $active);
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    /** @return list<array{id: string, label: string, lastSeenAt: int, current: bool}> */
    public function active(SessionInterface $session, User $user): array
    {
        $digest = self::digest($session);
        $stmt = $this->connection->pdo()->prepare('SELECT id, session_digest, user_agent, last_seen_at'
            . ' FROM auth_browser_sessions WHERE user_id = ? AND token_version = ? AND expires_at > ?'
            . ' ORDER BY last_seen_at DESC, id');
        $stmt->execute([$user->id, $user->getTokenVersion(), time()]);
        $devices = [];
        while (true) {
            /** @var array<string, mixed>|false $row PDO::FETCH_ASSOC returns an associative row or false. */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                break;
            }
            $seen = $row['last_seen_at'];
            if (!is_string($row['id']) || !is_string($row['user_agent']) || !is_string($row['session_digest'])
                || (!is_int($seen) && !is_string($seen))) {
                throw new \UnexpectedValueException('Unexpected browser session row types.');
            }
            $devices[] = ['id' => $row['id'], 'label' => $row['user_agent'], 'lastSeenAt' => (int) $seen,
                'current' => hash_equals($digest, $row['session_digest'])];
        }
        return $devices;
    }

    public function revokeOther(SessionInterface $session, User $user, string $id): bool
    {
        $stmt = $this->connection->pdo()->prepare('DELETE FROM auth_browser_sessions'
            . ' WHERE id = ? AND user_id = ? AND token_version = ? AND expires_at > ? AND session_digest <> ?');
        $stmt->execute([$id, $user->id, $user->getTokenVersion(), time(), self::digest($session)]);
        return $stmt->rowCount() === 1;
    }

    public function close(SessionInterface $session): void
    {
        $this->connection->pdo()->prepare('DELETE FROM auth_browser_sessions WHERE session_digest = ?')
            ->execute([self::digest($session)]);
    }

    private function expiresAt(int $now): int
    {
        return $now + max(1, $this->config->getInt('session.lifetime', 7200) ?? 7200);
    }
}
