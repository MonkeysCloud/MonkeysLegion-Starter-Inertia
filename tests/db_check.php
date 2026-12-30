<?php

declare(strict_types=1);

use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\DI\Container;

$container = require dirname(__DIR__) . '/bootstrap.php';
if (!$container instanceof Container) {
    throw new RuntimeException('Expected the application bootstrap to return the container.');
}
$conn = $container->get(ConnectionInterface::class);
if (!$conn instanceof ConnectionInterface) {
    throw new RuntimeException('The application database connection is not configured.');
}

print_r($conn->query('SELECT VERSION()')->fetchAll());
