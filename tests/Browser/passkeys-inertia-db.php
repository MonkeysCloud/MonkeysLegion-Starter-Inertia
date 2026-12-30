<?php

declare(strict_types=1);

$root = getenv('ML_INERTIA_FIXTURE_DIR') ?: '';
$engine = getenv('DB_CONNECTION');
$action = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || !is_dir($root) || !str_starts_with(basename($root), 'ml-inertia-passkeys-')
    || !in_array($engine, ['mysql', 'sqlite'], true) || !in_array($action, ['initialize', 'enable-totp'], true)) {
    exit(2);
}
if ($engine === 'sqlite') {
    if (getenv('DB_DATABASE') !== $root . '/users.sqlite') {
        exit(2);
    }
    $db = new PDO('sqlite:' . $root . '/users.sqlite');
    $db->exec('PRAGMA foreign_keys = ON');
} else {
    $port = getenv('DB_PORT') ?: '';
    $password = getenv('DB_PASSWORD') ?: '';
    if (getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'passkey_fixture'
        || !ctype_digit($port) || !preg_match('/\A[0-9a-f]{48}\z/', $password)) {
        exit(2);
    }
    $deadline = microtime(true) + 55;
    do {
        try {
            $db = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=passkey_fixture', 'root', $password, [PDO::ATTR_TIMEOUT => 2]);
            break;
        } catch (PDOException) {
            usleep(250000);
        }
    } while (microtime(true) < $deadline);
    if (!isset($db)) {
        throw new RuntimeException('Disposable MySQL fixture did not become ready.');
    }
}

$secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
if ($action === 'enable-totp') {
    if (!is_file($root . '/initialized')) {
        exit(2);
    }
    // Model the committed account row after TOTP enrollment from a separate connection.
    $update = $db->prepare('UPDATE users SET two_factor_secret = ?, token_version = token_version + 1 WHERE email = ? AND two_factor_secret IS NULL');
    $update->execute([$secret, 'member@example.test']);
    exit($update->rowCount() === 1 ? 0 : 1);
}

$id = $engine === 'mysql' ? 'BIGINT UNSIGNED' : 'INTEGER';
$tail = $engine === 'mysql' ? ' ENGINE=InnoDB' : '';
$repo = dirname(__DIR__, 2);
$db->exec("CREATE TABLE users (id $id PRIMARY KEY, email VARCHAR(254) NOT NULL UNIQUE, name VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL, token_version INTEGER NOT NULL DEFAULT 1, email_verified_at TIMESTAMP NULL,
    remember_token TEXT, two_factor_secret TEXT, two_factor_recovery_codes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)$tail");
$apply = static function (string $file) use ($db, $repo): void {
    $sql = file_get_contents($repo . '/' . $file);
    if ($sql === false) {
        throw new RuntimeException('Missing fixture migration: ' . $file);
    }
    $sql = preg_replace('/^--.*$/m', '', $sql);
    if ($sql === null) {
        throw new RuntimeException('Could not strip comments from fixture migration: ' . $file);
    }
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') {
            $db->exec($statement);
        }
    }
};
foreach (['vendor/monkeyscloud/monkeyslegion-auth/migrations/account-actions.sql',
    'database/migrations/browser-sessions.sql', 'database/migrations/totp-enrollment.sql'] as $file) {
    $apply($file);
}
$insert = $db->prepare('INSERT INTO users (id,email,name,password_hash,email_verified_at,two_factor_secret) VALUES (?,?,?,?,?,?)');
$password = password_hash('fixture-password', PASSWORD_BCRYPT, ['cost' => 4]);
$insert->execute([1, 'member@example.test', 'Fixture', $password, '2026-01-01 00:00:00', null]);
$insert->execute([2, 'mfa@example.test', 'Fixture', $password, '2026-01-01 00:00:00', $secret]);
// Apply the additive schema to an existing starter, not a database with stock verifier tables.
$db->prepare('INSERT INTO auth_browser_sessions (id,session_digest,user_id,token_version,user_agent,last_seen_at,expires_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([str_repeat('a', 32), str_repeat('b', 64), 1, 1, 'Existing fixture session', time(), time() + 3600]);
$snapshot = static fn (): array => [
    $db->query('SELECT * FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    $db->query('SELECT * FROM auth_browser_sessions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
];
$before = $snapshot();
$apply('database/optional/passkey-ownership/' . $engine . '.sql');
if ($snapshot() !== $before) {
    throw new RuntimeException('Passkey migration unexpectedly modified existing accounts or sessions.');
}
foreach (['inertia_passkey_owners', 'webauthn_credentials', 'webauthn_challenges'] as $table) {
    if ((int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Passkey migration unexpectedly backfilled ' . $table);
    }
}
if (!touch($root . '/initialized')) {
    throw new RuntimeException('Could not mark the disposable fixture as initialized.');
}
