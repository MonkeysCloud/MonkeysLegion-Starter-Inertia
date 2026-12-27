<?php
declare(strict_types=1);

use MonkeysLegion\Testing\Browser\Browser;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[$script, $origin, $nodeProject] = $argv;
(new Browser($origin, stepTimeoutMs: 10_000, nodeProject: $nodeProject))
    ->visit('/sign-in')
    ->assertSee('Sign in')
    ->click('a[href="/sign-up"]')
    ->assertSee('Create an account')
    ->waitForVisible('#sign-up-email')
    ->run();

echo "Testing browser smoke: Inertia sign-in and sign-up views rendered.\n";
