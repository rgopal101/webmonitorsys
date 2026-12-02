<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/Integrations.php';
try {
    $result = run_subscription_maintenance();
    fwrite(STDOUT, gmdate('c') . ' expired=' . $result['expired'] . ' reminded=' . $result['reminded'] . PHP_EOL);
} catch (Throwable $error) {
    error_log('Subscription maintenance cron failed: ' . $error->getMessage());
    fwrite(STDERR, "Subscription maintenance failed. Check the PHP error log.\n");
    exit(1);
}