<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/DataService.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$directory = $argv[1] ?? '';
if ($directory === '' || !is_dir($directory)) {
    fwrite(STDERR, "Usage: php bin/import-csv.php /path/to/private-export-folder\n");
    exit(2);
}

$tables = [
    'profiles' => API_TABLE_COLUMNS['profiles'],
    'user_roles' => API_TABLE_COLUMNS['user_roles'],
    'user_subscriptions' => API_TABLE_COLUMNS['user_subscriptions'],
    'websites' => API_TABLE_COLUMNS['websites'],
    'activity_logs' => API_TABLE_COLUMNS['activity_logs'],
    'payments' => API_TABLE_COLUMNS['payments'],
    'site_settings' => API_TABLE_COLUMNS['site_settings'],
    'smtp_settings' => API_TABLE_COLUMNS['smtp_settings'],
    'paypal_settings' => API_TABLE_COLUMNS['paypal_settings'],
    'razorpay_settings' => API_TABLE_COLUMNS['razorpay_settings'],
];
$pdo = db();
$pdo->beginTransaction();
try {
    $profilesFile = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'profiles.csv';
    if (is_file($profilesFile)) {
        $file = fopen($profilesFile, 'rb');
        if ($file === false) throw new RuntimeException('Could not read profiles.csv.');
        $headers = fgetcsv($file);
        if (!is_array($headers)) throw new RuntimeException('profiles.csv has no header row.');
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $userInsert = $pdo->prepare("INSERT IGNORE INTO users (id, email, password_hash, email_verified_at, status) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?)");
        $profileInsert = $pdo->prepare('INSERT IGNORE INTO profiles (id, user_id, full_name, email, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        while (($values = fgetcsv($file)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            $userId = (string) ($row['user_id'] ?? '');
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if ($userId === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
            $status = ($row['status'] ?? 'active') === 'disabled' ? 'disabled' : 'active';
            $userInsert->execute([$userId, $email, password_hash(random_token(), PASSWORD_DEFAULT), $status]);
            $createdAt = !empty($row['created_at']) && strtotime((string) $row['created_at']) !== false ? gmdate('Y-m-d H:i:s', (int) strtotime((string) $row['created_at'])) : now_utc();
            $updatedAt = !empty($row['updated_at']) && strtotime((string) $row['updated_at']) !== false ? gmdate('Y-m-d H:i:s', (int) strtotime((string) $row['updated_at'])) : $createdAt;
            $profileInsert->execute([$row['id'] ?? new_id(), $userId, (string) ($row['full_name'] ?? ''), $email, $status, $createdAt, $updatedAt]);
        }
        fclose($file);
    }

    foreach ($tables as $table => $allowedColumns) {
        $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $table . '.csv';
        if (!is_file($path) || $table === 'profiles') continue;
        $file = fopen($path, 'rb');
        if ($file === false) throw new RuntimeException('Could not read ' . $table . '.csv.');
        $headers = fgetcsv($file);
        if (!is_array($headers)) {
            fclose($file);
            continue;
        }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $columns = array_values(array_intersect($headers, $allowedColumns));
        if ($table === 'site_settings') $columns = ['id', 'setting_key', 'setting_value'];
        if ($columns === []) {
            fclose($file);
            continue;
        }
        $sql = 'INSERT IGNORE INTO `' . $table . '` (' . implode(', ', array_map(static fn($field) => '`' . $field . '`', $columns)) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        if ($table === 'site_settings') {
            $sql = 'INSERT INTO `site_settings` (`id`, `setting_key`, `setting_value`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_at` = UTC_TIMESTAMP()';
        }
        $insert = $pdo->prepare($sql);
        while (($values = fgetcsv($file)) !== false) {
            if (count($values) !== count($headers)) continue;
            $row = array_combine($headers, $values);
            $insertValues = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                if ($table === 'site_settings' && $column === 'id' && !$value) $value = new_id();
                if ($value === '' && in_array($column, ['website_id', 'user_id', 'response_time_ms', 'http_status_code', 'last_checked_at', 'current_period_start', 'current_period_end', 'stripe_customer_id', 'stripe_subscription_id', 'paypal_subscription_id', 'transaction_id', 'order_id'], true)) $value = null;
                if ($value !== null && in_array($column, ['created_at', 'updated_at', 'last_checked_at', 'current_period_start', 'current_period_end', 'sent_at'], true) && $value !== '') {
                    $timestamp = strtotime((string) $value);
                    $value = $timestamp === false ? null : gmdate('Y-m-d H:i:s', $timestamp);
                }
                if ($column === 'tracking_enabled' && $value !== null) $value = in_array(strtolower((string) $value), ['1', 'true', 't', 'yes'], true) ? 1 : 0;
                if ($column === 'metadata' && $value === '') $value = null;
                if ($column === 'metadata' && is_string($value) && $value !== '') json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                $insertValues[] = $value;
            }
            $insert->execute($insertValues);
        }
        fclose($file);
    }
    $pdo->commit();
    fwrite(STDOUT, "CSV import finished. Imported accounts have temporary random passwords; each user must use Forgot Password before signing in.\n");
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Import failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}