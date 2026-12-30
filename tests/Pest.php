<?php

declare(strict_types=1);

/**
 * MonKeysLegion Framework — Pest PHP Bootstrap
 *
 * Pest loads tests/Pest.php automatically when run through vendor/bin/pest.
 *
 * Usage in tests/Pest.php:
 *   <?php
 *   declare(strict_types=1);
 *
 *   uses(\MonkeysLegion\Testing\TestCase::class);
 *   uses(\MonkeysLegion\Testing\PestAdapter::class);
 *   uses(\MonkeysLegion\Testing\Concerns\RefreshDatabase::class);
 *   uses(\MonkeysLegion\Testing\Concerns\InteractsWithDatabase::class);
 *   uses(\MonkeysLegion\Testing\Concerns\FakesServices::class);
 *
 *   // Architecture testing
 *   arch('it uses strict types in all PHP files')
 *       ->expect('App\\')
 *       ->toUseStrictTypes();
 *
 *   arch('controllers are final')
 *       ->expect('App\\Controller\\')
 *       ->toBeFinal();
 *
 *   arch('entities use strict types')
 *       ->expect('App\\Entity\\')
 *       ->toUseStrictTypes();
 *
 *   // Example test
 *   it('can get homepage', function () {
 *       $this->get('/')->assertOk();
 *   });
 */

// This file is a documentation bootstrap. It only loads if Pest is installed.
if (!function_exists('test') || !class_exists(\Pest\TestSuite::class)) {
    return;
}

// The Pest tap proxy forwards calls to the protected FakesServices methods.
if (!function_exists('fakeQueue')) {
    function fakeQueue(): \MonkeysLegion\Testing\Fakes\QueueFake
    {
        $test = test();
        $fake = $test instanceof \Pest\Support\HigherOrderTapProxy ? $test->__call('fakeQueue', []) : null;
        if (!$fake instanceof \MonkeysLegion\Testing\Fakes\QueueFake) {
            throw new \LogicException('fakeQueue() requires an active Pest test using FakesServices.');
        }
        return $fake;
    }
}

if (!function_exists('fakeMail')) {
    function fakeMail(): \MonkeysLegion\Testing\Fakes\MailFake
    {
        $test = test();
        $fake = $test instanceof \Pest\Support\HigherOrderTapProxy ? $test->__call('fakeMail', []) : null;
        if (!$fake instanceof \MonkeysLegion\Testing\Fakes\MailFake) {
            throw new \LogicException('fakeMail() requires an active Pest test using FakesServices.');
        }
        return $fake;
    }
}

if (!function_exists('fakeEvents')) {
    function fakeEvents(): \MonkeysLegion\Testing\Fakes\EventFake
    {
        $test = test();
        $fake = $test instanceof \Pest\Support\HigherOrderTapProxy ? $test->__call('fakeEvents', []) : null;
        if (!$fake instanceof \MonkeysLegion\Testing\Fakes\EventFake) {
            throw new \LogicException('fakeEvents() requires an active Pest test using FakesServices.');
        }
        return $fake;
    }
}
