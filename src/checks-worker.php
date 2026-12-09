<?php

// Background process for the speed-up "Dashboard checks in the background":
// php src/checks-worker.php. Started by the tool itself (Checks::queue, when the dashboard
// checks a site or GitHub); it ends after 10 idle minutes or when the speed-up is switched off.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/bootstrap.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', DeployTool\Worker::logFile());
set_time_limit(0);

try {
    DeployTool\Checks::main();
} catch (\Throwable $e) {
    error_log('Dashboard checks: ' . $e->getMessage());
    exit(1);
}
