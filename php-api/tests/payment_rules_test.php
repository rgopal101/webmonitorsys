<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/Integrations.php';

$expected = [
    'starter' => ['usd' => '1.00', 'inr' => 99, 'domains' => 5, 'emails' => 2],
    'professional' => ['usd' => '5.00', 'inr' => 499, 'domains' => 10, 'emails' => 5],
    'unlimited' => ['usd' => '15.00', 'inr' => 1499, 'domains' => 999, 'emails' => 999],
];
foreach ($expected as $plan => $rules) {
    foreach ($rules as $field => $value) {
        if (PLAN_CATALOG[$plan][$field] !== $value) {
            throw new RuntimeException("Payment rule failed for {$plan}.{$field}");
        }
    }
}
echo "Payment prices and limits passed.\n";