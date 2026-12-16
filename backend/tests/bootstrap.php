<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

$testDatabase = getenv('TEST_DB_DATABASE') ?: 'app_test';

putenv('DB_DATABASE='.$testDatabase);
$_ENV['DB_DATABASE'] = $testDatabase;
$_SERVER['DB_DATABASE'] = $testDatabase;
