<?php

declare(strict_types=1);

namespace App\Service;

use MonkeysLegion\Mlc\Config;

/** Portable password-reset credential envelope; storage still owns single use. */
final readonly class SignedPasswordReset
{
    public const TTL = 1800;
    private const DOMAIN = "monkeyslegion:password-reset\0";
    private const TOKEN = '[a-f0-9]{64}';

    private function __construct(#[\SensitiveParameter] private string $key)
    {
    }

    public static function fromConfig(Config $config): ?self
    {
        $encoded = $config->getString('app.key', '') ?? '';
        if (str_starts_with($encoded, 'base64:')) {
            $encoded = substr($encoded, 7);
        }
        $key = base64_decode($encoded, true);
        return $key !== false && strlen($key) === 32 ? new self($key) : null;
    }

    /** Build the browser landing URL exclusively from the configured origin. */
    public static function landingUrl(Config $config): ?string
    {
        $url = $config->getString('app.url', '') ?? '';
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }
        $loopback = in_array($parts['host'], ['localhost', '127.0.0.1', '[::1]'], true);
        if ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' && $loopback)) {
            return null;
        }
        return rtrim($url, '/') . '/reset-password';
    }

    public function sign(#[\SensitiveParameter] string $token, int $expiry): string
    {
        $payload = "v1.{$expiry}.{$token}";
        return $payload . '.' . $this->mac($payload);
    }

    public function verify(#[\SensitiveParameter] string $credential, int $now): ?string
    {
        $shape = '/\A(v1\.([1-9][0-9]{0,11})\.(' . self::TOKEN . '))\.(' . self::TOKEN . ')\z/';
        if (preg_match($shape, $credential, $parts) !== 1 || (int) $parts[2] <= $now) {
            return null;
        }
        return hash_equals($this->mac($parts[1]), $parts[4]) ? $parts[3] : null;
    }

    private function mac(#[\SensitiveParameter] string $payload): string
    {
        return hash_hmac('sha256', self::DOMAIN . $payload, $this->key);
    }
}
