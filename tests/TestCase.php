<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * Every test boots with a fresh, migrated SQLite database in memory.
     * Locale defaults to Persian so tests assert against real fa strings.
     */
    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('fa');
    }
}
