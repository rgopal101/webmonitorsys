<?php
declare(strict_types=1);

const API_TABLE_COLUMNS = [
    'profiles' => ['id', 'user_id', 'full_name', 'email', 'status', 'created_at', 'updated_at'],
    'user_roles' => ['id', 'user_id', 'role'],
    'user_subscriptions' => ['id', 'user_id', 'plan', 'max_domains', 'max_emails', 'stripe_customer_id', 'stripe_subscription_id', 'paypal_subscription_id', 'payment_provider', 'status', 'current_period_start', 'current_period_end', 'created_at', 'updated_at'],
    'websites' => ['id', 'user_id', 'name', 'url', 'owner_email', 'tracking_enabled', 'status', 'response_time_ms', 'http_status_code', 'last_error', 'last_checked_at', 'last_notified_status', 'created_at', 'updated_at'],
    'activity_logs' => ['id', 'website_id', 'event_type', 'message', 'created_at'],
    'payments' => ['id', 'user_id', 'amount', 'currency', 'payment_method', 'transaction_id', 'order_id', 'status', 'plan', 'metadata', 'created_at', 'updated_at'],
    'site_settings' => ['id', 'setting_key', 'setting_value', 'created_at', 'updated_at'],
    'smtp_settings' => ['id', 'host', 'port', 'email', 'password', 'encryption', 'created_at', 'updated_at'],
    'paypal_settings' => ['id', 'client_id', 'client_secret', 'mode', 'created_at', 'updated_at'],
    'razorpay_settings' => ['id', 'key_id', 'key_secret', 'mode', 'created_at', 'updated_at'],
];

function quote_table(string $table): string
{
    if (!array_key_exists($table, API_TABLE_COLUMNS)) {
        fail('Unknown data collection.', 404);
    }
    return '`' . $table . '`';
}

function table_role(string $table, ?array $user, string $method): void
{
    if ($table === 'site_settings' && $method === 'GET') {
        return;
    }
    if (!$user) {
        fail('Please sign in to continue.', 401);
    }
    if (in_array($table, ['smtp_settings', 'paypal_settings', 'razorpay_settings'], true)) {
        require_roles(['admin']);
        return;
    }
    if (in_array($table, ['profiles', 'user_roles'], true) && in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
        require_roles(['admin']);
        return;
    }
    if ($table === 'site_settings' && $method !== 'GET') {
        require_roles(['admin']);
        return;
    }
    if ($table === 'user_subscriptions' && $method !== 'GET') {
        require_roles(['admin']);
        return;
    }
    if ($table === 'payments') {
        if ($method === 'GET') {
            return;
        }
        if ($user['role'] === 'admin') {
            return;
        }
        fail('Payments can only be changed by the payment service.', 403);
    }
    if ($table === 'activity_logs') {
        if ($method === 'GET') {
            return;
        }
        require_roles(['admin', 'manager']);
        return;
    }
    if ($table === 'websites' && in_array($method, ['POST', 'PATCH', 'DELETE'], true)) {
        if (in_array($user['role'], ['admin', 'manager'], true)) {
            return;
        }
        return;
    }
    if ($table === 'profiles' && $method === 'GET' && $user['role'] !== 'admin') {
        return;
    }
    if ($table === 'user_roles' && $method === 'GET' && !in_array($user['role'], ['admin', 'manager'], true)) {
        return;
    }
    if ($table === 'user_subscriptions' && $method === 'GET') {
        return;
    }
}

function data_scope(string $table, array $user, array &$where, array &$params): void
{
    if ($table === 'site_settings') {
        return;
    }
    $role = $user['role'];
    if ($role === 'admin' || ($role === 'manager' && in_array($table, ['websites', 'activity_logs', 'user_roles', 'user_subscriptions', 'payments'], true))) {
        return;
    }
    if ($table === 'profiles' || $table === 'user_roles' || $table === 'user_subscriptions' || $table === 'payments') {
        $where[] = '`' . $table . '`.`user_id` = ?';
        $params[] = $user['id'];
        return;
    }
    if ($table === 'websites') {
        $where[] = '`websites`.`user_id` = ?';
        $params[] = $user['id'];
        return;
    }
    if ($table === 'activity_logs') {
        $where[] = 'EXISTS (SELECT 1 FROM websites scoped_w WHERE scoped_w.id = activity_logs.website_id AND scoped_w.user_id = ?)';
        $params[] = $user['id'];
    }
}

function build_data_filters(string $table, array $filters, array &$where, array &$params): void
{
    $columns = API_TABLE_COLUMNS[$table];
    foreach ($filters as $field => $operations) {
        if (!in_array((string) $field, $columns, true) || !is_array($operations)) {
            fail('Invalid filter.');
        }
        foreach ($operations as $operator => $value) {
            $column = '`' . $table . '`.`' . $field . '`';
            if (is_date_column((string) $field) && is_string($value) && $value !== 'null' && !in_array((string) $operator, ['in', 'is'], true)) {
                $value = normalize_date_value($value);
            }
            switch ((string) $operator) {
                case 'eq':
                    $where[] = $value === 'null' ? "{$column} IS NULL" : "{$column} = ?";
                    if ($value !== 'null') $params[] = $value;
                    break;
                case 'ne':
                    $where[] = $value === 'null' ? "{$column} IS NOT NULL" : "{$column} <> ?";
                    if ($value !== 'null') $params[] = $value;
                    break;
                case 'is':
                    $where[] = $value === 'null' ? "{$column} IS NULL" : "{$column} IS ?";
                    if ($value !== 'null') $params[] = $value;
                    break;
                case 'gte':
                case 'lte':
                case 'gt':
                case 'lt':
                    $symbol = ['gte' => '>=', 'lte' => '<=', 'gt' => '>', 'lt' => '<'][$operator];
                    $where[] = "{$column} {$symbol} ?";
                    $params[] = $value;
                    break;
                case 'in':
                    $items = json_decode((string) $value, true);
                    if (!is_array($items) || count($items) > 200) fail('Invalid filter list.');
                    if ($items === []) {
                        $where[] = '1 = 0';
                    } else {
                        $where[] = $column . ' IN (' . implode(',', array_fill(0, count($items), '?')) . ')';
                        array_push($params, ...$items);
                    }
                    break;
                default:
                    fail('Unsupported filter operation.');
            }
        }
    }
}

function normalize_db_row(array $row): array
{
    if (array_key_exists('tracking_enabled', $row)) {
        $row['tracking_enabled'] = (bool) $row['tracking_enabled'];
    }
    if (isset($row['metadata']) && is_string($row['metadata'])) {
        $decoded = json_decode($row['metadata'], true);
        $row['metadata'] = is_array($decoded) ? $decoded : new stdClass();
    }
    return $row;
}

function is_date_column(string $column): bool
{
    return in_array($column, ['created_at', 'updated_at', 'last_checked_at', 'current_period_start', 'current_period_end'], true);
}

function normalize_date_value(mixed $value): mixed
{
    if (!is_string($value) || $value === '' || $value === 'null') {
        return $value;
    }
    $timestamp = strtotime($value);
    if ($timestamp === false) {
        fail('Invalid date or time value.');
    }
    return gmdate('Y-m-d H:i:s', $timestamp);
}

function website_notification_emails(mixed $value): array
{
    if (!is_string($value)) {
        fail('At least one valid notification email is required.');
    }
    $emails = array_values(array_unique(array_filter(array_map(
        static fn(string $email): string => strtolower(trim($email)),
        explode(',', $value)
    ))));
    if ($emails === []) {
        fail('At least one valid notification email is required.');
    }
    foreach ($emails as $email) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            fail('Every notification email must be a valid email address.');
        }
    }
    return $emails;
}

function active_subscription_for_user(string $userId): array
{
    $stmt = db()->prepare("SELECT max_domains, max_emails FROM user_subscriptions WHERE user_id = ? AND status IN ('active','trialing') AND current_period_end > UTC_TIMESTAMP() LIMIT 1");
    $stmt->execute([$userId]);
    $subscription = $stmt->fetch();
    if (!$subscription) {
        fail('Your free trial or subscription is not active. Please renew your plan.', 403);
    }
    return $subscription;
}

function validate_website_record(array $record, array $user, bool $isNew): array
{
    if ($isNew && !in_array($user['role'], ['admin', 'manager'], true)) {
        $record['user_id'] = $user['id'];
        $subscription = active_subscription_for_user($user['id']);
        $count = db()->prepare('SELECT COUNT(*) FROM websites WHERE user_id = ?');
        $count->execute([$user['id']]);
        if ((int) $count->fetchColumn() >= (int) $subscription['max_domains']) {
            fail('Your plan has reached its website limit.', 403);
        }
    }
    if ($isNew || array_key_exists('name', $record)) {
        $name = trim((string) ($record['name'] ?? ''));
        if ($name === '' || strlen($name) > 191) {
            fail('Website name is required and must be 191 characters or fewer.');
        }
        $record['name'] = $name;
    }
    if ($isNew || array_key_exists('url', $record)) {
        $url = trim((string) ($record['url'] ?? ''));
        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            fail('Enter a valid website address beginning with http:// or https://.');
        }
        $record['url'] = $url;
    }
    if ($isNew || array_key_exists('owner_email', $record)) {
        $emails = website_notification_emails($record['owner_email'] ?? null);
        if (!in_array($user['role'], ['admin', 'manager'], true)) {
            $subscription = active_subscription_for_user($user['id']);
            if (count($emails) > (int) $subscription['max_emails']) {
                fail('Your plan has reached its notification email limit per website.', 403);
            }
        }
        $record['owner_email'] = implode(', ', $emails);
    }
    return $record;
}

function handle_data_request(string $table, string $method, array $user): never
{
    quote_table($table);
    table_role($table, $user, $method);
    $pdo = db();
    if ($method === 'GET') {
        $where = [];
        $params = [];
        build_data_filters($table, $_GET['filter'] ?? [], $where, $params);
        data_scope($table, $user, $where, $params);
        $sql = 'SELECT `' . $table . '`.* FROM `' . $table . '`';
        if ($where !== []) $sql .= ' WHERE ' . implode(' AND ', $where);
        $orderParts = [];
        foreach (explode(',', (string) ($_GET['order'] ?? '')) as $order) {
            if ($order === '') continue;
            [$field, $direction] = array_pad(explode('.', $order, 2), 2, 'asc');
            if (in_array($field, API_TABLE_COLUMNS[$table], true)) {
                $orderParts[] = '`' . $table . '`.`' . $field . '` ' . (strtolower($direction) === 'desc' ? 'DESC' : 'ASC');
            }
        }
        if ($orderParts !== []) $sql .= ' ORDER BY ' . implode(', ', $orderParts);
        $limit = filter_var($_GET['limit'] ?? 500, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]) ?: 500;
        $sql .= ' LIMIT ' . $limit;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map('normalize_db_row', $stmt->fetchAll());
        if ($table === 'activity_logs' && str_contains((string) ($_GET['select'] ?? ''), 'websites(')) {
            $websiteStmt = $pdo->prepare('SELECT id, name, url, status FROM websites WHERE id = ? LIMIT 1');
            foreach ($rows as &$row) {
                $row['websites'] = null;
                if (!empty($row['website_id'])) {
                    $websiteStmt->execute([$row['website_id']]);
                    $related = $websiteStmt->fetch();
                    $row['websites'] = $related ?: null;
                }
            }
            unset($row);
        }
        send_json(['data' => $rows, 'error' => null]);
    }

    if ($method === 'POST') {
        $body = request_json();
        $records = array_is_list($body) ? $body : [$body];
        if ($records === [] || count($records) > 100) fail('No valid records were provided.');
        $created = [];
        foreach ($records as $record) {
            if (!is_array($record)) fail('Invalid record.');
            if ($table === 'websites') {
                $record = validate_website_record($record, $user, true);
            }
            if ($table === 'profiles' && isset($record['user_id'])) {
                $record['id'] = $record['id'] ?? new_id();
                $record['email'] = (string) ($record['email'] ?? '');
            }
            if ($table === 'site_settings') {
                $key = (string) ($record['setting_key'] ?? '');
                if ($key === '') fail('Setting name is required.');
                $stmt = $pdo->prepare('INSERT INTO site_settings (id, setting_key, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = UTC_TIMESTAMP()');
                $stmt->execute([new_id(), $key, (string) ($record['setting_value'] ?? '')]);
                $created[] = ['setting_key' => $key, 'setting_value' => (string) ($record['setting_value'] ?? '')];
                continue;
            }
            $row = array_intersect_key($record, array_flip(API_TABLE_COLUMNS[$table]));
            $row['id'] = $row['id'] ?? new_id();
            if ($table === 'user_roles' && !in_array(($row['role'] ?? 'viewer'), ['admin', 'manager', 'viewer'], true)) fail('Invalid role.');
            if ($row === ['id' => $row['id']]) fail('No valid fields were provided.');
            foreach ($row as $key => $value) {
                if ($key === 'metadata' && is_array($value)) $row[$key] = json_encode($value, JSON_THROW_ON_ERROR);
                if ($key === 'tracking_enabled') $row[$key] = $value ? 1 : 0;
                if (is_date_column($key) && $value !== null) $row[$key] = normalize_date_value($value);
            }
            $columns = array_keys($row);
            $sql = 'INSERT INTO `' . $table . '` (' . implode(', ', array_map(static fn($field) => '`' . $field . '`', $columns)) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
            if ($table === 'user_roles') {
                $sql .= ' ON DUPLICATE KEY UPDATE `role` = VALUES(`role`)';
            }
            $pdo->prepare($sql)->execute(array_values($row));
            $created[] = $row;
        }
        send_json(['data' => $created, 'error' => null], 201);
    }

    if ($method === 'PATCH' || $method === 'DELETE') {
        $body = $method === 'PATCH' ? request_json() : [];
        if ($method === 'PATCH' && $table === 'site_settings') {
            $keyFilter = $_GET['filter']['setting_key']['eq'] ?? null;
            if (is_string($keyFilter)) {
                $stmt = $pdo->prepare('INSERT INTO site_settings (id, setting_key, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = UTC_TIMESTAMP()');
                $stmt->execute([new_id(), $keyFilter, (string) ($body['setting_value'] ?? '')]);
                send_json(['data' => null, 'error' => null]);
            }
        }
        $where = [];
        $params = [];
        build_data_filters($table, $_GET['filter'] ?? [], $where, $params);
        data_scope($table, $user, $where, $params);
        if ($where === []) fail('A record filter is required.', 400);
        if ($method === 'DELETE') {
            $pdo->prepare('DELETE FROM `' . $table . '` WHERE ' . implode(' AND ', $where))->execute($params);
            if ($table === 'profiles') {
                $userId = $_GET['filter']['user_id']['eq'] ?? '';
                if (is_string($userId) && $userId !== '') $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
            }
            send_json(['data' => null, 'error' => null]);
        }
        if (!is_array($body) || $body === []) fail('No update fields were provided.');
        $updates = array_intersect_key($body, array_flip(API_TABLE_COLUMNS[$table]));
        unset($updates['id'], $updates['created_at'], $updates['user_id']);
        if ($table === 'websites') {
            $updates = validate_website_record($updates, $user, false);
        }
        if ($table === 'user_roles' && isset($updates['role']) && !in_array($updates['role'], ['admin', 'manager', 'viewer'], true)) {
            fail('Invalid role.');
        }
        if ($table === 'profiles' && $user['role'] !== 'admin') {
            $updates = array_intersect_key($updates, array_flip(['full_name']));
        }
        if ($table === 'profiles' && isset($body['status']) && $user['role'] === 'admin') {
            $userId = $_GET['filter']['user_id']['eq'] ?? '';
            if (is_string($userId) && $userId !== '') {
                $userStatus = $body['status'] === 'active' ? 'active' : 'disabled';
                $pdo->prepare('UPDATE users SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$userStatus, $userId]);
            }
        }
        if ($table === 'websites' && isset($updates['tracking_enabled'])) $updates['tracking_enabled'] = $updates['tracking_enabled'] ? 1 : 0;
        if ($table === 'payments' && isset($updates['metadata']) && is_array($updates['metadata'])) $updates['metadata'] = json_encode($updates['metadata'], JSON_THROW_ON_ERROR);
        foreach ($updates as $key => $value) {
            if (is_date_column($key) && $value !== null) $updates[$key] = normalize_date_value($value);
        }
        if ($updates !== []) {
            $set = implode(', ', array_map(static fn($field) => '`' . $field . '` = ?', array_keys($updates)));
            $pdo->prepare('UPDATE `' . $table . '` SET ' . $set . ' WHERE ' . implode(' AND ', $where))
                ->execute([...array_values($updates), ...$params]);
        }
        send_json(['data' => null, 'error' => null]);
    }
    fail('Unsupported data operation.', 405);
}