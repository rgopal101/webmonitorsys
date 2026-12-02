<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/Integrations.php';
try {
    $result = run_monitoring();
    fwrite(STDOUT, gmdate('c') . ' checked=' . $result['checked'] . PHP_EOL);
} catch (Throwable $error) {
    error_log('Website monitoring cron failed: ' . $error->getMessage());
    fwrite(STDERR, "Monitoring job failed. Check the PHP error log.\n");
    exit(1);
}