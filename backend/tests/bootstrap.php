<?php

declare(strict_types=1);

/*
 * Run the tests against a separate PostgreSQL database (TEST_DB_DATABASE),
 * so that refreshing the schema between tests never touches application data.
 * Set here rather than in phpunit.xml so that the name stays configurable.
 */

require __DIR__.'/../vendor/autoload.php';

$testDatabase = getenv('TEST_DB_DATABASE') ?: 'app_test';

putenv('DB_DATABASE='.$testDatabase);
$_ENV['DB_DATABASE'] = $testDatabase;
$_SERVER['DB_DATABASE'] = $testDatabase;
