<?php

declare(strict_types=1);

/*
 * PHPUnit runs this file once before any test (see bootstrap="..." in
 * phpunit.xml).
 *
 * It points the tests at a separate PostgreSQL database (TEST_DB_DATABASE,
 * default "app_test"). Tests reset the schema between runs, so running them
 * against the app's own database would delete real data.
 *
 * Why here and not in phpunit.xml? An <env> entry there can only hold a fixed
 * value. Reading TEST_DB_DATABASE here keeps the name configurable from
 * docker-compose.yml / .env.
 */

// Composer's autoloader. Without a bootstrap file PHPUnit loads this itself;
// with one, the bootstrap has to.
require __DIR__.'/../vendor/autoload.php';

// getenv() returns false when the variable isn't set; "?:" falls back to the default.
$testDatabase = getenv('TEST_DB_DATABASE') ?: 'app_test';

// PHP keeps environment variables in three places, and Laravel's env()
// helper can read any of them. Set all three so the override always wins.
putenv('DB_DATABASE='.$testDatabase);
$_ENV['DB_DATABASE'] = $testDatabase;
$_SERVER['DB_DATABASE'] = $testDatabase;
