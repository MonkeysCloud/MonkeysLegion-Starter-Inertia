<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;

final class ResponseArray
{
    /** @return array<array-key, mixed> */
    public static function decode(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($body, 'Expected a JSON object or array in the response.');

        return $body;
    }

    /**
     * @param array<array-key, mixed> $parent
     * @return array<array-key, mixed>
     */
    public static function child(array $parent, string $key): array
    {
        Assert::assertArrayHasKey($key, $parent);
        $value = $parent[$key];
        Assert::assertIsArray($value, "Expected '$key' to contain an array.");

        return $value;
    }
}
