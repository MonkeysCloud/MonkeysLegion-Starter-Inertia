<?php

declare(strict_types=1);

namespace Tests\Feature;

use FilesystemIterator;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;

trait AssertsFixtureResponses
{
    /** @return array<array-key, mixed> */
    protected static function jsonBody(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($body);
        return $body;
    }

    /** @return array<array-key, mixed> */
    protected static function inertiaProps(ResponseInterface $response): array
    {
        $body = self::jsonBody($response);
        $props = $body['props'] ?? null;
        Assert::assertIsArray($props);
        return $props;
    }

    private static function queryFixture(PDO $db, string $sql): PDOStatement
    {
        $statement = $db->query($sql);
        Assert::assertInstanceOf(PDOStatement::class, $statement, $sql);
        return $statement;
    }

    private static function removeFixtureDirectory(string $dir): void
    {
        foreach (new FilesystemIterator($dir) as $file) {
            // FilesystemIterator defaults to CURRENT_AS_FILEINFO.
            Assert::assertInstanceOf(\SplFileInfo::class, $file);
            unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
