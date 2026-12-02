<?php
declare(strict_types=1);

/**
 * Minimal dependency-free test harness (no Composer needed on CI or the host).
 */

$GLOBALS["__tests"] = [];
$GLOBALS["__assertions"] = 0;

function test(string $name, callable $fn): void { $GLOBALS["__tests"][] = [$name, $fn]; }

function assert_true($cond, string $msg = "expected true"): void
{
  $GLOBALS["__assertions"]++;
  if (!$cond) throw new RuntimeException($msg);
}

function assert_same($expected, $actual, string $msg = ""): void
{
  $GLOBALS["__assertions"]++;
  if ($expected !== $actual) {
    throw new RuntimeException(($msg ? $msg . ": " : "") . "expected " . var_export($expected, true) . ", got " . var_export($actual, true));
  }
}

function run_tests(): int
{
  $failed = 0;
  foreach ($GLOBALS["__tests"] as [$name, $fn]) {
    try {
      $fn();
      echo "  ok   {$name}\n";
    } catch (Throwable $e) {
      $failed++;
      echo "  FAIL {$name}\n       " . $e->getMessage() . "\n       at " . $e->getFile() . ":" . $e->getLine() . "\n";
    }
  }
  $total = count($GLOBALS["__tests"]);
  echo "\n{$total} tests, {$GLOBALS["__assertions"]} assertions, {$failed} failed\n";
  return $failed > 0 ? 1 : 0;
}
