<?php
declare(strict_types=1);

/**
 * Guards against routing to files that .gitignore keeps out of the repo
 * (e.g. api/v1/routes/admin.* is ignored for private debug routes). Such a
 * file would exist on a developer's machine but be missing after a clean
 * checkout or deploy, causing a PHP fatal error (found in review of #27).
 */

require_once __DIR__ . "/harness.php";

/** Intentionally private routes that live only on the server (never in git). */
const PRIVATE_SERVER_ONLY_ROUTES = ["admin.leads.get.php"];

test("router: no route required by index.php is excluded by .gitignore", function () {
  $root = dirname(__DIR__, 2);
  $index = (string)file_get_contents($root . "/api/v1/index.php");
  preg_match_all('#require __DIR__ \. "/routes/([^"]+)"#', $index, $m);
  assert_true(count($m[1]) > 10, "found route requires");
  $ignored = [];
  foreach (array_unique($m[1]) as $file) {
    $path = "api/v1/routes/" . $file;
    $out = [];
    $code = 1;
    exec("cd " . escapeshellarg($root) . " && git check-ignore -q " . escapeshellarg($path) . " 2>/dev/null", $out, $code);
    if ($code === 0 && !in_array($file, PRIVATE_SERVER_ONLY_ROUTES, true)) $ignored[] = $path;
  }
  assert_same([], $ignored, "routes that would be missing from a clean checkout");
});
