<?php

declare(strict_types=1);

namespace Tests\Feature;

use PDO;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidationPreviewDemoTest extends FeatureTestCase
{
    private const string ORIGIN = 'http://preview.test';
    private const string ENDPOINT = self::ORIGIN . '/account/validation-preview-demo';
    private ?string $database = null;

    private function bootDemo(bool $enabled): void
    {
        $this->database = tempnam(sys_get_temp_dir(), 'ml-preview-') ?: throw new \RuntimeException('No fixture file');
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $this->database;
        $_ENV['APP_URL'] = self::ORIGIN;
        $_ENV['VALIDATION_PREVIEW_DEMO_ENABLED'] = $enabled ? 'true' : 'false';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->database !== null) {
            unlink($this->database);
        }
        parent::tearDown();
    }

    public function testDemoIsDisabledByDefault(): void
    {
        $this->bootDemo(false);
        [$cookies, $csrf] = $this->signInForm();
        $this->assertStatus($this->write($cookies, $csrf, [], preview: true), 404);
        $this->assertStatus($this->write($cookies, $csrf, [], preview: false), 404);
    }

    public function testPreviewChecksFullTypedBodyWithoutSavingAndNormalSubmitSaves(): void
    {
        $this->bootDemo(true);
        $this->createMember();
        [$cookies, $csrf] = $this->signInForm();
        $valid = ['label' => 'Fixture', 'quantity' => 3, 'includeNote' => false];
        $this->assertStatus($this->write($cookies, $csrf, $valid, preview: true), 401);
        $this->assertStatus($this->write($cookies, $csrf, $valid, preview: false), 401);

        $login = $this->dispatch($this->createRequest('POST', self::ORIGIN . '/sign-in', [
            'Origin' => self::ORIGIN, 'X-CSRF-Token' => $csrf,
        ])->withCookieParams($cookies)->withParsedBody([
            'email' => 'member@example.test', 'password' => 'fixture-password',
        ]));
        $this->assertStatus($login, 303);
        self::assertSame('/account', $login->getHeaderLine('Location'));
        $cookies = $this->cookies($login);
        $before = $this->account($cookies);
        self::assertSame(['saved' => null], $before['validationPreviewDemo']);
        $csrf = $before['csrf'];

        $this->assertStatus($this->write($cookies, null, $valid, preview: true), 419);
        $this->assertStatus($this->write($cookies, null, $valid, preview: false), 419);
        $invalid = $valid;
        $invalid['quantity'] = '3';
        foreach ([true, false] as $preview) {
            $response = $this->write($cookies, $csrf, $invalid, preview: $preview);
            $this->assertStatus($response, 422);
            $errors = self::jsonBody($response)['errors'] ?? null;
            self::assertIsArray($errors);
            $error = $errors[0] ?? null;
            self::assertIsArray($error);
            self::assertSame('quantity', $error['field']);
        }
        $response = $this->write($cookies, $csrf, $valid, preview: true);
        $this->assertStatus($response, 204);
        self::assertSame('true', $response->getHeaderLine('Precognition-Success'));
        self::assertSame('', (string) $response->getBody());
        self::assertSame(['saved' => null], $this->account($cookies)['validationPreviewDemo']);

        $submit = $this->write($cookies, $csrf, $valid, preview: false);
        $this->assertStatus($submit, 200);
        self::assertFalse($submit->hasHeader('Precognition-Success'));
        self::assertSame(['saved' => $valid], $this->account($cookies)['validationPreviewDemo']);
    }

    private function createMember(): void
    {
        $db = new PDO('sqlite:' . $this->database);
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT, password_hash TEXT,
            token_version INT, email_verified_at TEXT, two_factor_secret TEXT, two_factor_recovery_codes TEXT,
            created_at TEXT, updated_at TEXT)');
        $db->prepare('INSERT INTO users VALUES (1, ?, ?, ?, 1, ?, NULL, NULL, ?, ?)')->execute([
            'member@example.test', 'Fixture', password_hash('fixture-password', PASSWORD_BCRYPT, ['cost' => 4]),
            '2026-01-01', '2026-01-01', '2026-01-01',
        ]);
        $db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/migrations/browser-sessions.sql'));
    }

    /** @return array{array<string, string>, string} */
    private function signInForm(): array
    {
        $response = $this->get(self::ORIGIN . '/sign-in', ['X-Inertia' => 'true']);
        $this->assertStatus($response, 200);
        $csrf = self::inertiaProps($response)['csrf'] ?? null;
        self::assertIsString($csrf);
        return [$this->cookies($response), $csrf];
    }

    /** @return array<string, string> */
    private function cookies(ResponseInterface $response): array
    {
        [$name, $value] = explode('=', explode(';', $response->getHeader('Set-Cookie')[0])[0], 2);
        return [$name => $value];
    }

    /**
     * @param array<string, string> $cookies
     * @return array{csrf: string, validationPreviewDemo: mixed}
     */
    private function account(array $cookies): array
    {
        $response = $this->dispatch($this->createRequest('GET', self::ORIGIN . '/account', ['X-Inertia' => 'true'])
            ->withCookieParams($cookies));
        $this->assertStatus($response, 200);
        $props = self::inertiaProps($response);
        $csrf = $props['csrf'] ?? null;
        self::assertIsString($csrf);
        self::assertArrayHasKey('validationPreviewDemo', $props);
        return ['csrf' => $csrf, 'validationPreviewDemo' => $props['validationPreviewDemo']];
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $body
     */
    private function write(array $cookies, ?string $csrf, array $body, bool $preview): ResponseInterface
    {
        $headers = ['Origin' => self::ORIGIN, 'Accept' => 'application/json', 'Content-Type' => 'application/json'];
        if ($csrf !== null) {
            $headers['X-CSRF-Token'] = $csrf;
        }
        if ($preview) {
            $headers['Precognition'] = 'true';
        }
        return $this->dispatch($this->createRequest('POST', self::ENDPOINT, $headers, json_encode(
            (object) $body,
            JSON_THROW_ON_ERROR,
        ))->withCookieParams($cookies));
    }
}
