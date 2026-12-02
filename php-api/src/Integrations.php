<?php
declare(strict_types=1);

const PLAN_CATALOG = [
    'starter' => ['usd' => '1.00', 'inr' => 99, 'domains' => 5, 'emails' => 2, 'name' => 'Starter Plan'],
    'professional' => ['usd' => '5.00', 'inr' => 499, 'domains' => 10, 'emails' => 5, 'name' => 'Professional Plan'],
    'unlimited' => ['usd' => '15.00', 'inr' => 1499, 'domains' => 999, 'emails' => 999, 'name' => 'Unlimited Plan'],
];

function outbound_request(string $url, string $method = 'GET', array $headers = [], ?string $body = null, int $timeout = 20): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for payment and website checks.');
    }
    $handle = curl_init($url);
    if ($handle === false) throw new RuntimeException('Could not start the network request.');
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADER => false,
    ]);
    if ($body !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($response === false) throw new RuntimeException($error !== '' ? $error : 'The remote service could not be reached.');
    $decoded = json_decode((string) $response, true);
    return ['status' => $status, 'body' => is_array($decoded) ? $decoded : (string) $response, 'raw' => (string) $response];
}

function public_target(string $url): array
{
    $parts = parse_url($url);
    if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
        throw new RuntimeException('Enter a valid website address using HTTP or HTTPS.');
    }
    $host = strtolower(trim((string) $parts['host'], '[]'));
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        throw new RuntimeException('Private and local network addresses cannot be checked.');
    }
    $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : gethostbynamel($host);
    if (!$addresses) {
        throw new RuntimeException('DNS resolution failed');
    }
    $publicIp = null;
    foreach ($addresses as $address) {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $publicIp = $address;
            break;
        }
    }
    if (!$publicIp) {
        throw new RuntimeException('Private and reserved network addresses cannot be checked.');
    }
    $parts['host'] = $host;
    $normalized = strtolower((string) $parts['scheme']) . '://' . (str_contains($host, ':') ? '[' . $host . ']' : $host);
    if (isset($parts['port'])) $normalized .= ':' . (int) $parts['port'];
    $normalized .= $parts['path'] ?? '/';
    if (isset($parts['query'])) $normalized .= '?' . $parts['query'];
    return [$normalized, $host, $publicIp];
}

function check_website(string $inputUrl): array
{
    $url = trim($inputUrl);
    if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    $started = microtime(true);
    $httpStatus = null;
    $lastError = null;
    $response = false;
    $method = 'HEAD';
    try {
        for ($hop = 0; $hop <= 5; $hop++) {
            [$url, $host, $ip] = public_target($url);
            $headers = ['User-Agent: Mozilla/5.0 (compatible; IsItOnlineMonitor/1.0)', 'Accept: text/html,application/xhtml+xml,*/*;q=0.8'];
            $handle = curl_init($url);
            if ($handle === false) throw new RuntimeException('Could not start the website check.');
            $timeout = max(1, min(15, (int) env_value('WEBSITE_CHECK_TIMEOUT', '10')));
            $port = (int) (parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80));
            $resolveAddress = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $redirectLocation = null;
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_NOBODY => $method === 'HEAD',
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $resolveAddress],
                CURLOPT_MAXFILESIZE => 65536,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$redirectLocation): int {
                    if (stripos($header, 'Location:') === 0) $redirectLocation = trim(substr($header, 9));
                    return strlen($header);
                },
            ]);
            $response = curl_exec($handle);
            $httpStatus = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = curl_error($handle);
            curl_close($handle);
            if ($response === false) throw new RuntimeException($error !== '' ? $error : 'Connection failed');
            if ($httpStatus === 403 && $method === 'HEAD') {
                $method = 'GET';
                $hop--;
                continue;
            }
            if ($httpStatus >= 300 && $httpStatus < 400 && is_string($redirectLocation) && $redirectLocation !== '') {
                if ($hop === 5) throw new RuntimeException('Too many redirects.');
                if (preg_match('#^https?://#i', $redirectLocation)) {
                    $url = $redirectLocation;
                } elseif (str_starts_with($redirectLocation, '//')) {
                    $url = (string) parse_url($url, PHP_URL_SCHEME) . ':' . $redirectLocation;
                } else {
                    $origin = (string) parse_url($url, PHP_URL_SCHEME) . '://' . (string) parse_url($url, PHP_URL_HOST);
                    $portFromUrl = parse_url($url, PHP_URL_PORT);
                    if ($portFromUrl) $origin .= ':' . $portFromUrl;
                    $url = str_starts_with($redirectLocation, '/') ? $origin . $redirectLocation : $origin . rtrim(dirname((string) parse_url($url, PHP_URL_PATH)), '/') . '/' . $redirectLocation;
                }
                continue;
            }
            break;
        }
        $elapsed = (int) round((microtime(true) - $started) * 1000);
        $status = ($httpStatus >= 200 && $httpStatus < 400) ? ($elapsed > 3000 ? 'slow' : 'online') : 'offline';
        if ($status === 'offline') {
            $cloudflareBlocked = $httpStatus === 403 && is_string($response) && preg_match('/cloudflare|cf-ray|cf-chl-/i', $response) === 1;
            $lastError = $cloudflareBlocked
                ? 'Blocked by Cloudflare WAF — site owner must whitelist monitoring IPs'
                : ($httpStatus === 403 ? 'HTTP 403 Forbidden' : 'HTTP ' . $httpStatus);
        }
        return ['status' => $status, 'responseTime' => $elapsed, 'url' => $url, 'httpStatusCode' => $httpStatus, 'lastError' => $lastError];
    } catch (Throwable $error) {
        $message = $error->getMessage();
        if (stripos($message, 'timed out') !== false || stripos($message, 'timeout') !== false) $message = 'Connection timeout';
        elseif (stripos($message, 'resolve') !== false || stripos($message, 'DNS') !== false) $message = 'DNS resolution failed';
        elseif (stripos($message, 'SSL') !== false || stripos($message, 'certificate') !== false) $message = 'SSL/TLS certificate error';
        elseif (stripos($message, 'refused') !== false) $message = 'Connection refused';
        return ['status' => 'offline', 'responseTime' => null, 'url' => $url, 'httpStatusCode' => $httpStatus, 'lastError' => $message];
    }
}

function plan_info(string $plan): array
{
    if (!isset(PLAN_CATALOG[$plan])) fail('Invalid plan.', 400);
    return PLAN_CATALOG[$plan];
}

function activate_paid_plan(string $userId, string $plan, string $provider, string $providerOrderId): string
{
    $info = plan_info($plan);
    $start = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $end = $start->modify('+1 month');
    $pdo = db();
    $stmt = $pdo->prepare('UPDATE user_subscriptions SET plan = ?, status = ?, payment_provider = ?, paypal_subscription_id = ?, max_domains = ?, max_emails = ?, current_period_start = ?, current_period_end = ?, updated_at = UTC_TIMESTAMP() WHERE user_id = ?');
    $stmt->execute([$plan, 'active', $provider, $provider === 'paypal' ? $providerOrderId : null, $info['domains'], $info['emails'], $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $userId]);
    if ($stmt->rowCount() === 0) {
        $exists = $pdo->prepare('SELECT id FROM user_subscriptions WHERE user_id = ? LIMIT 1');
        $exists->execute([$userId]);
        if (!$exists->fetchColumn()) {
            $pdo->prepare('INSERT INTO user_subscriptions (id, user_id, plan, status, payment_provider, max_domains, max_emails, current_period_start, current_period_end, paypal_subscription_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([new_id(), $userId, $plan, 'active', $provider, $info['domains'], $info['emails'], $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $provider === 'paypal' ? $providerOrderId : null]);
        }
    }
    $pdo->prepare('UPDATE websites SET tracking_enabled = 1, updated_at = UTC_TIMESTAMP() WHERE user_id = ?')->execute([$userId]);
    return $end->format(DateTimeInterface::ATOM);
}

function payment_settings(string $table): array
{
    $row = db()->query('SELECT * FROM `' . $table . '` ORDER BY created_at ASC LIMIT 1')->fetch();
    if (!$row) fail(ucfirst(str_replace('_settings', '', $table)) . ' settings are not configured.', 503);
    return $row;
}

function paypal_access_token(array $settings): array
{
    $base = $settings['mode'] === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    $response = outbound_request($base . '/v1/oauth2/token', 'POST', [
        'Authorization: Basic ' . base64_encode($settings['client_id'] . ':' . $settings['client_secret']),
        'Content-Type: application/x-www-form-urlencoded',
    ], 'grant_type=client_credentials');
    if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['body']) || empty($response['body']['access_token'])) {
        throw new RuntimeException('PayPal could not authorize this payment request.');
    }
    return [$base, $response['body']['access_token']];
}

function paypal_create_order(array $body): array
{
    $user = require_user();
    $plan = (string) ($body['plan'] ?? '');
    $info = plan_info($plan);
    $settings = payment_settings('paypal_settings');
    if ($settings['client_id'] === '' || $settings['client_secret'] === '') fail('PayPal credentials are not configured.', 503);
    [$base, $token] = paypal_access_token($settings);
    $response = outbound_request($base . '/v2/checkout/orders', 'POST', [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ], json_encode([
        'intent' => 'CAPTURE',
        'purchase_units' => [[
            'description' => $info['name'],
            'custom_id' => $user['id'] . '|' . $plan,
            'amount' => ['currency_code' => 'USD', 'value' => $info['usd']],
        ]],
        'application_context' => [
            'brand_name' => 'Isitonlineornot',
            'return_url' => app_url() . '/pricing?payment=success',
            'cancel_url' => app_url() . '/pricing?payment=cancelled',
        ],
    ], JSON_THROW_ON_ERROR));
    $order = $response['body'];
    if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($order) || empty($order['id'])) {
        throw new RuntimeException('PayPal could not create the payment order.');
    }
    $approval = null;
    foreach (($order['links'] ?? []) as $link) if (($link['rel'] ?? '') === 'approve') $approval = $link['href'] ?? null;
    if (!$approval) throw new RuntimeException('PayPal did not provide an approval link.');
    db()->prepare('INSERT INTO payments (id, user_id, amount, currency, payment_method, order_id, status, plan, metadata) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([new_id(), $user['id'], $info['usd'], 'USD', 'paypal', $order['id'], 'pending', $plan, json_encode(['provider_status' => $order['status'] ?? 'CREATED'])]);
    return ['order_id' => $order['id'], 'approval_url' => $approval];
}

function paypal_capture_order(array $body): array
{
    $user = require_user();
    $orderId = trim((string) ($body['order_id'] ?? ''));
    if ($orderId === '' || strlen($orderId) > 191) fail('Payment order was not found.');
    $pdo = db();
    $find = $pdo->prepare('SELECT * FROM payments WHERE order_id = ? AND user_id = ? AND payment_method = ? LIMIT 1');
    $find->execute([$orderId, $user['id'], 'paypal']);
    $record = $find->fetch();
    if (!$record) fail('Payment order was not found.', 404);
    if ($record['status'] === 'completed') return ['success' => true, 'plan' => $record['plan'], 'already_processed' => true];
    $settings = payment_settings('paypal_settings');
    [$base, $token] = paypal_access_token($settings);
    $response = outbound_request($base . '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', 'POST', [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ], '{}');
    $capture = $response['body'];
    if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($capture) || ($capture['status'] ?? '') !== 'COMPLETED') {
        fail('PayPal has not confirmed the payment.', 400);
    }
    $unit = $capture['purchase_units'][0] ?? [];
    $captured = $unit['payments']['captures'][0] ?? [];
    $amount = $captured['amount'] ?? [];
    if (($amount['currency_code'] ?? '') !== 'USD' || number_format((float) ($amount['value'] ?? 0), 2, '.', '') !== number_format((float) $record['amount'], 2, '.', '') || ($unit['custom_id'] ?? '') !== $user['id'] . '|' . $record['plan']) {
        fail('The payment details do not match this order.', 400);
    }
    $pdo->beginTransaction();
    try {
        $update = $pdo->prepare("UPDATE payments SET status = 'completed', transaction_id = ?, metadata = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'");
        $update->execute([(string) ($captured['id'] ?? $orderId), json_encode(['paypal_status' => $capture['status']]), $record['id']]);
        if ($update->rowCount() === 1) {
            $periodEnd = activate_paid_plan($user['id'], (string) $record['plan'], 'paypal', $orderId);
        } else {
            $periodEnd = null;
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    return ['success' => true, 'plan' => $record['plan'], 'period_end' => $periodEnd];
}

function razorpay_request(string $path, string $method, array $settings, ?array $payload = null): array
{
    $headers = ['Authorization: Basic ' . base64_encode($settings['key_id'] . ':' . $settings['key_secret'])];
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    $response = outbound_request('https://api.razorpay.com/v1/' . ltrim($path, '/'), $method, $headers, $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR));
    if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($response['body'])) {
        throw new RuntimeException('Razorpay could not complete the payment request.');
    }
    return $response['body'];
}

function razorpay_create_order(array $body): array
{
    $user = require_user();
    $plan = (string) ($body['plan'] ?? '');
    $info = plan_info($plan);
    $settings = payment_settings('razorpay_settings');
    if ($settings['key_id'] === '' || $settings['key_secret'] === '') fail('Razorpay credentials are not configured.', 503);
    $order = razorpay_request('orders', 'POST', $settings, [
        'amount' => $info['inr'] * 100,
        'currency' => 'INR',
        'receipt' => 'rcpt_' . bin2hex(random_bytes(8)),
        'notes' => ['user_id' => $user['id'], 'plan' => $plan],
    ]);
    if (empty($order['id'])) throw new RuntimeException('Razorpay did not return an order ID.');
    db()->prepare('INSERT INTO payments (id, user_id, amount, currency, payment_method, order_id, status, plan, metadata) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([new_id(), $user['id'], number_format((float) $info['inr'], 2, '.', ''), 'INR', 'razorpay', $order['id'], 'pending', $plan, json_encode(['plan_name' => $info['name'], 'customer_name' => (string) ($body['customer_name'] ?? ''), 'customer_email' => $user['email']])]);
    return [
        'order_id' => $order['id'],
        'amount' => (int) ($order['amount'] ?? ($info['inr'] * 100)),
        'currency' => 'INR',
        'key_id' => $settings['key_id'],
        'plan_name' => $info['name'],
        'prefill' => ['name' => (string) ($body['customer_name'] ?? ''), 'email' => $user['email'], 'contact' => (string) ($body['customer_contact'] ?? '')],
    ];
}

function complete_razorpay_payment(string $orderId, array $providerPayment, array $record): array
{
    $amountPaise = (int) round(((float) $record['amount']) * 100);
    if (($providerPayment['status'] ?? '') !== 'captured' || (int) ($providerPayment['amount'] ?? 0) !== $amountPaise || ($providerPayment['currency'] ?? '') !== 'INR' || ($providerPayment['order_id'] ?? '') !== $orderId) {
        fail('Razorpay has not confirmed the expected payment amount.', 400);
    }
    if ($record['status'] === 'completed') return ['status' => 'paid', 'plan' => $record['plan'], 'already_processed' => true];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $update = $pdo->prepare("UPDATE payments SET status = 'completed', transaction_id = ?, metadata = ?, updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'pending'");
        $metadata = json_decode((string) ($record['metadata'] ?? '{}'), true) ?: [];
        $metadata['razorpay_payment_status'] = 'captured';
        $update->execute([$providerPayment['id'], json_encode($metadata), $record['id']]);
        if ($update->rowCount() === 1) {
            $periodEnd = activate_paid_plan((string) $record['user_id'], (string) $record['plan'], 'razorpay', $orderId);
        } else {
            $periodEnd = null;
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    return ['status' => 'paid', 'success' => true, 'plan' => $record['plan'], 'period_end' => $periodEnd, 'transaction_id' => $providerPayment['id']];
}

function razorpay_check_payment(array $body): array
{
    $user = require_user();
    $orderId = trim((string) ($body['order_id'] ?? ''));
    if ($orderId === '') fail('Payment order ID is required.');
    $stmt = db()->prepare('SELECT * FROM payments WHERE order_id = ? AND user_id = ? AND payment_method = ? LIMIT 1');
    $stmt->execute([$orderId, $user['id'], 'razorpay']);
    $record = $stmt->fetch();
    if (!$record) return ['status' => 'not_found'];
    if ($record['status'] === 'completed') return ['status' => 'paid', 'plan' => $record['plan'], 'already_processed' => true];
    $settings = payment_settings('razorpay_settings');
    $order = razorpay_request('orders/' . rawurlencode($orderId), 'GET', $settings);
    $payments = razorpay_request('orders/' . rawurlencode($orderId) . '/payments', 'GET', $settings);
    foreach (($payments['items'] ?? []) as $payment) {
        if (($payment['status'] ?? '') === 'captured') return complete_razorpay_payment($orderId, $payment, $record);
    }
    return ['status' => (string) ($order['status'] ?? 'attempted'), 'payment_statuses' => array_values(array_map(static fn($item) => $item['status'] ?? 'unknown', $payments['items'] ?? []))];
}

function razorpay_verify_payment(array $body): array
{
    $user = require_user();
    $orderId = trim((string) ($body['razorpay_order_id'] ?? ''));
    $paymentId = trim((string) ($body['razorpay_payment_id'] ?? ''));
    $signature = trim((string) ($body['razorpay_signature'] ?? ''));
    if ($orderId === '' || $paymentId === '' || $signature === '') fail('Missing payment verification details.');
    $stmt = db()->prepare('SELECT * FROM payments WHERE order_id = ? AND user_id = ? AND payment_method = ? LIMIT 1');
    $stmt->execute([$orderId, $user['id'], 'razorpay']);
    $record = $stmt->fetch();
    if (!$record) fail('Payment order was not found.', 404);
    $settings = payment_settings('razorpay_settings');
    $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, (string) $settings['key_secret']);
    if (!hash_equals($expected, $signature)) fail('Payment verification failed. Invalid signature.', 400);
    $providerPayment = razorpay_request('payments/' . rawurlencode($paymentId), 'GET', $settings);
    if (($providerPayment['order_id'] ?? '') !== $orderId) fail('The payment does not belong to this order.', 400);
    return complete_razorpay_payment($orderId, $providerPayment, $record);
}

function send_smtp_test(array $body): array
{
    $user = require_roles(['admin']);
    $to = trim((string) ($body['email'] ?? $user['email']));
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) fail('Enter a valid recipient email address.');
    send_mail($to, 'SMTP test — Isitonlineornot', email_shell('Email delivery is working', '<p>This message confirms that the configured SMTP account can send email.</p>', 'Open dashboard', app_url() . '/admin/settings'));
    return ['success' => true];
}

function send_status_alert(array $site, string $status, array $result): void
{
    $isDown = $status === 'offline';
    $istTime = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('d M Y, g:i a');
    $label = $isDown ? 'DOWN' : 'back ONLINE';
    $title = $isDown ? 'Website is down' : 'Website is back online';
    $body = '<p>Website: <strong>' . escape_html((string) $site['name']) . '</strong></p><p>Address: <a href="' . escape_html((string) $site['url']) . '">' . escape_html((string) $site['url']) . '</a></p><p>Status: <strong>' . escape_html($status) . '</strong></p><p>Detected: ' . escape_html($istTime) . ' IST</p><p>Response: ' . escape_html((string) ($result['responseTime'] ?? 'No response')) . ' ms</p>';
    $subject = ($isDown ? '🔴 ALERT: ' : '🟢 RECOVERY: ') . (string) $site['name'] . ' is ' . $label . ' — ' . $istTime . ' IST';
    send_mail((string) $site['owner_email'], $subject, email_shell($title, $body, 'Visit website', (string) $site['url']));
}

function run_monitoring(?string $onlyWebsiteId = null): array
{
    $sql = 'SELECT * FROM websites WHERE tracking_enabled = 1';
    $params = [];
    if ($onlyWebsiteId !== null) {
        $sql .= ' AND id = ?';
        $params[] = $onlyWebsiteId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $sites = $stmt->fetchAll();
    $results = [];
    foreach ($sites as $site) {
        $check = check_website((string) $site['url']);
        $previous = (string) ($site['last_notified_status'] ?: $site['status']);
        $changed = $previous !== $check['status'];
        $pdo = db();
        $pdo->prepare('UPDATE websites SET status = ?, response_time_ms = ?, http_status_code = ?, last_error = ?, last_checked_at = UTC_TIMESTAMP(), last_notified_status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([$check['status'], $check['responseTime'], $check['httpStatusCode'], $check['lastError'], $changed ? $check['status'] : $site['last_notified_status'], $site['id']]);
        $event = $changed ? ($check['status'] === 'online' ? 'recovery' : 'outage') : $check['status'];
        $detail = $check['lastError'] ? ' Reason: ' . $check['lastError'] : '';
        log_activity((string) $site['id'], $event, $site['name'] . ' (' . $site['url'] . ') check: ' . $check['status'] . '. ' . ($check['responseTime'] !== null ? 'Response time: ' . $check['responseTime'] . 'ms' : 'No response') . $detail);
        if ($changed) {
            try {
                send_status_alert($site, $check['status'], $check);
            } catch (Throwable $mailError) {
                error_log('Monitoring alert email failed: ' . $mailError->getMessage());
            }
        }
        $results[] = ['id' => $site['id'], 'name' => $site['name'], 'url' => $site['url']] + $check;
    }
    return ['checked' => count($results), 'results' => $results];
}

function run_subscription_maintenance(): array
{
    $pdo = db();
    $stmt = $pdo->query("SELECT s.*, p.email, p.full_name FROM user_subscriptions s JOIN profiles p ON p.user_id = s.user_id WHERE s.status IN ('active','trialing') AND s.current_period_end IS NOT NULL");
    $subscriptions = $stmt->fetchAll();
    $result = ['expired' => 0, 'reminded' => 0, 'errors' => []];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    foreach ($subscriptions as $sub) {
        $end = new DateTimeImmutable((string) $sub['current_period_end'], new DateTimeZone('UTC'));
        $days = (int) ceil(($end->getTimestamp() - $now->getTimestamp()) / 86400);
        if ($days <= 0) {
            $pdo->prepare("UPDATE user_subscriptions SET status = 'suspended', max_domains = 0, max_emails = 0, updated_at = UTC_TIMESTAMP() WHERE id = ?")
                ->execute([$sub['id']]);
            $pdo->prepare('UPDATE websites SET tracking_enabled = 0, updated_at = UTC_TIMESTAMP() WHERE user_id = ?')->execute([$sub['user_id']]);
            $insert = $pdo->prepare('INSERT IGNORE INTO subscription_reminders (id, subscription_id, reminder_key) VALUES (?, ?, ?)');
            $insert->execute([new_id(), $sub['id'], 'expired']);
            if ($insert->rowCount() === 1) {
                try {
                    send_mail((string) $sub['email'], 'Subscription expired — monitoring suspended', email_shell('Your plan has expired', '<p>Your ' . escape_html((string) $sub['plan']) . ' plan has expired and monitoring has been suspended.</p>', 'Renew plan', app_url() . '/pricing'));
                } catch (Throwable $error) {
                    $result['errors'][] = 'Email delivery failed for ' . $sub['email'];
                }
            }
            $result['expired']++;
            continue;
        }
        if (!in_array($days, [7, 3, 1], true)) continue;
        $key = 'd' . $days;
        $insert = $pdo->prepare('INSERT IGNORE INTO subscription_reminders (id, subscription_id, reminder_key) VALUES (?, ?, ?)');
        $insert->execute([new_id(), $sub['id'], $key]);
        if ($insert->rowCount() !== 1) continue;
        try {
            $when = (new DateTimeImmutable((string) $sub['current_period_end'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y');
            send_mail((string) $sub['email'], 'Subscription expiring in ' . $days . ' day' . ($days > 1 ? 's' : ''), email_shell('Subscription renewal reminder', '<p>Your ' . escape_html((string) $sub['plan']) . ' plan expires on ' . escape_html($when) . '.</p>', 'Renew plan', app_url() . '/pricing'));
            $result['reminded']++;
        } catch (Throwable $error) {
            $result['errors'][] = 'Email delivery failed for ' . $sub['email'];
        }
    }
    return $result;
}

function handle_function(string $name, array $body): array
{
    return match ($name) {
        'check-website' => check_website((string) ($body['url'] ?? '')),
        'monitor-websites' => run_monitoring_authorized(),
        'check-subscriptions' => run_subscription_maintenance_authorized(),
        'send-auth-email' => (($body['type'] ?? '') === 'recovery' ? auth_forgot_password($body) : ['success' => true]),
        'send-welcome-email' => ['success' => true, 'message' => 'Verification is sent as part of account creation.'],
        'paypal-create-order' => paypal_create_order($body),
        'paypal-capture-order' => paypal_capture_order($body),
        'razorpay-create-order' => razorpay_create_order($body),
        'razorpay-check-payment' => razorpay_check_payment($body),
        'razorpay-verify-payment' => razorpay_verify_payment($body),
        'test-smtp' => send_smtp_test($body),
        default => throw new RuntimeException('Unknown service action.', 404),
    };
}

function run_monitoring_authorized(): array
{
    require_roles(['admin', 'manager']);
    return run_monitoring();
}

function run_subscription_maintenance_authorized(): array
{
    require_roles(['admin']);
    return run_subscription_maintenance();
}