<?php
declare(strict_types=1);

// Runs every *Test.php file in this directory: php tests/php/run.php
require_once __DIR__ . "/harness.php";
foreach (glob(__DIR__ . "/*Test.php") ?: [] as $file) require_once $file;
exit(run_tests());
