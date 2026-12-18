<?php

declare(strict_types=1);

namespace App\Service;

use PDO;

/** Serialize account-owned inserts and deletion on the users row. */
final class AccountTransaction
{
    /**
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    public static function run(PDO $db, callable $work): mixed
    {
        if ($db->inTransaction() || $db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new \LogicException('Account writes require their own exception-mode transaction.');
        }
        if (!$db->beginTransaction()) {
            throw new \RuntimeException('Could not begin the account transaction.');
        }
        try {
            $result = $work($db);
            if (!$db->commit()) {
                throw new \RuntimeException('Could not commit the account change.');
            }
            return $result;
        } catch (\Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    /** @return array<string, mixed>|null */
    public static function lockUser(PDO $db, int $id): ?array
    {
        // SQLite serializes writers and rejects writes from an invalidated read snapshot.
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ?' . self::rowLock($db));
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $row === false ? null : $row;
    }

    public static function rowLock(PDO $db): string
    {
        return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }
}
