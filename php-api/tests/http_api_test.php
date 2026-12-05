<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (env_value('API_TEST_ALLOW_DATABASE_RESET') !== '1' || env_value('DB_NAME') !== 'isitonline_test') {
    fwrite(STDERR, "Refusing to run: set API_TEST_ALLOW_DATABASE_RESET=1 and use a disposable DB_NAME=isitonline_test database.\n");
    exit(2);
}
$baseUrl = rtrim(env_value('TEST_API_URL', 'http://127.0.0.1:8001/api'), '/');
$emails = ['viewer@example.test', 'admin@example.test', 'verify@example.test'];
$assertions = 0;

function check_value(bool $condition, string $message): void
{
    global $assertions;
    $assertions++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class TestClient
{
    private string $cookieFile;
    private string $csrf = '';

    public function __construct(private readonly string $baseUrl)
    {
        $this->cookieFile = tempnam(sys_get_temp_dir(), 'isitonline-test-cookie-');
        if ($this->cookieFile === false) throw new RuntimeException('Could not create a cookie jar.');
    }

    public function __destruct()
    {
        if (is_file($this->cookieFile)) unlink($this->cookieFile);
    }

    public function session(): array
    {
        return $this->request('GET', '/auth/session');
    }

    public function request(string $method, string $path, ?array $body = null, bool $withCsrf = true): array
    {
        $headers = ['Accept: application/json'];
        if ($withCsrf && $this->csrf !== '') $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
        }
        $handle = curl_init($this->baseUrl . $path);
        if ($handle === false) throw new RuntimeException('Could not initialize the test request.');
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($payload !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        $raw = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($raw === false) throw new RuntimeException('HTTP test request failed: ' . $error);
        $decoded = json_decode((string) $raw, true);
        $data = is_array($decoded) ? $decoded : ['raw' => (string) $raw];
        $this->csrf = (string) ($data['csrf_token'] ?? $data['data']['csrf_token'] ?? $this->csrf);
        return ['status' => $status, 'body' => $data];
    }
}

$pdo = db();
$cleanup = static function () use ($pdo, $emails): void {
    $placeholders = implode(',', array_fill(0, count($emails), '?'));
    $pdo->prepare("DELETE FROM users WHERE email IN ({$placeholders})")->execute($emails);
    $pdo->prepare("DELETE FROM site_settings WHERE setting_key = 'api_test_setting'")->execute();
};

try {
    $cleanup();
    $now = now_utc();
    $trialEnd = gmdate('Y-m-d H:i:s', time() + 15 * 86400);
    $ids = [];
    foreach ([
        'viewer' => ['viewer@example.test', 'ViewerPass!234', 'Test Viewer', 'viewer'],
        'admin' => ['admin@example.test', 'AdminPass!234', 'Test Admin', 'admin'],
    ] as $key => [$email, $password, $name, $role]) {
        $id = new_id();
        $ids[$key] = $id;
        $pdo->prepare('INSERT INTO users (id, email, password_hash, email_verified_at, status) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $email, password_hash($password, PASSWORD_DEFAULT), $now, 'active']);
        $pdo->prepare('INSERT INTO profiles (id, user_id, full_name, email) VALUES (?, ?, ?, ?)')
            ->execute([new_id(), $id, $name, $email]);
        $pdo->prepare('INSERT INTO user_roles (id, user_id, role) VALUES (?, ?, ?)')->execute([new_id(), $id, $role]);
        $pdo->prepare('INSERT INTO user_subscriptions (id, user_id, plan, max_domains, max_emails, status, current_period_start, current_period_end) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([new_id(), $id, 'free', 1, 1, 'trialing', $now, $trialEnd]);
    }

    $anonymous = new TestClient($baseUrl);
    $health = $anonymous->request('GET', '/health', null, false);
    check_value($health['status'] === 200 && $health['body']['status'] === 'ok', 'Health check failed.');
    $blocked = $anonymous->request('GET', '/data/profiles', null, false);
    check_value($blocked['status'] === 401, 'Anonymous profile access must be rejected.');
    $publicSettings = $anonymous->request('GET', '/data/site_settings', null, false);
    check_value($publicSettings['status'] === 200, 'Public site settings must be readable.');

    $viewer = new TestClient($baseUrl);
    $session = $viewer->session();
    check_value($session['status'] === 200 && $session['body']['session'] === null, 'New session should be anonymous.');
    $missingCsrf = $viewer->request('POST', '/auth/login', ['email' => 'viewer@example.test', 'password' => 'ViewerPass!234'], false);
    check_value($missingCsrf['status'] === 419, 'Writes without CSRF must be rejected.');
    $login = $viewer->request('POST', '/auth/login', ['email' => 'viewer@example.test', 'password' => 'ViewerPass!234']);
    check_value($login['status'] === 200 && $login['body']['data']['user']['role'] === 'viewer', 'Viewer login failed.');

    $profiles = $viewer->request('GET', '/data/profiles');
    check_value($profiles['status'] === 200 && count($profiles['body']['data']) === 1 && $profiles['body']['data'][0]['user_id'] === $ids['viewer'], 'Viewer profile scope leaked another account.');

    $created = $viewer->request('POST', '/data/websites', [
        'user_id' => $ids['admin'],
        'name' => 'Example',
        'url' => 'https://example.com',
        'owner_email' => 'Viewer@Example.test',
        'tracking_enabled' => true,
    ]);
    check_value($created['status'] === 201, 'Viewer could not create the first website: ' . json_encode($created['body']));
    $websiteId = (string) $created['body']['data'][0]['id'];
    check_value($created['body']['data'][0]['user_id'] === $ids['viewer'], 'Browser-supplied website ownership was trusted.');
    check_value($created['body']['data'][0]['owner_email'] === 'viewer@example.test', 'Notification email normalization failed.');

    $limit = $viewer->request('POST', '/data/websites', ['name' => 'Second', 'url' => 'https://example.org', 'owner_email' => 'viewer@example.test']);
    check_value($limit['status'] === 403, 'Free plan domain limit was not enforced.');
    $emailLimit = $viewer->request('PATCH', '/data/websites?filter[id][eq]=' . rawurlencode($websiteId), ['owner_email' => 'one@example.test, two@example.test']);
    check_value($emailLimit['status'] === 403, 'Free plan notification email limit was not enforced.');
    $invalidUrl = $viewer->request('PATCH', '/data/websites?filter[id][eq]=' . rawurlencode($websiteId), ['url' => 'file:///etc/passwd']);
    check_value($invalidUrl['status'] === 400, 'Invalid website URL update was accepted.');

    $isoDate = '2026-12-05T07:30:00.000Z';
    $dateUpdate = $viewer->request('PATCH', '/data/websites?filter[id][eq]=' . rawurlencode($websiteId), ['last_checked_at' => $isoDate, 'status' => 'online', 'response_time_ms' => 42]);
    check_value($dateUpdate['status'] === 200, 'ISO date update failed: ' . json_encode($dateUpdate['body']));
    $website = $viewer->request('GET', '/data/websites?filter[id][eq]=' . rawurlencode($websiteId));
    check_value($website['body']['data'][0]['last_checked_at'] === '2026-12-05 07:30:00', 'ISO date was not converted for MySQL.');

    $settingsWrite = $viewer->request('PATCH', '/data/site_settings?filter[setting_key][eq]=logo_url', ['setting_value' => 'not-allowed']);
    check_value($settingsWrite['status'] === 403, 'Viewer changed an administrator setting.');
    $paymentWrite = $viewer->request('POST', '/data/payments', ['amount' => 1, 'currency' => 'USD', 'payment_method' => 'paypal', 'status' => 'completed']);
    check_value($paymentWrite['status'] === 403, 'Viewer created a payment record directly.');
    $privateCheck = $viewer->request('POST', '/functions/check-website', ['url' => 'http://127.0.0.1']);
    check_value($privateCheck['status'] === 200 && str_contains(strtolower((string) $privateCheck['body']['data']['lastError']), 'private'), 'Private network check was not blocked.');

    $admin = new TestClient($baseUrl);
    $admin->session();
    $adminLogin = $admin->request('POST', '/auth/login', ['email' => 'admin@example.test', 'password' => 'AdminPass!234']);
    check_value($adminLogin['status'] === 200 && $adminLogin['body']['data']['user']['role'] === 'admin', 'Admin login failed.');
    $settingWrite = $admin->request('PATCH', '/data/site_settings?filter[setting_key][eq]=api_test_setting', ['setting_value' => 'works', 'updated_at' => $isoDate]);
    check_value($settingWrite['status'] === 200, 'Admin setting upsert failed.');
    $settingRead = $anonymous->request('GET', '/data/site_settings?filter[setting_key][eq]=api_test_setting', null, false);
    check_value(($settingRead['body']['data'][0]['setting_value'] ?? null) === 'works', 'Saved setting was not readable: ' . json_encode($settingRead));

    $roleUpsert = $admin->request('POST', '/data/user_roles', ['user_id' => $ids['viewer'], 'role' => 'manager']);
    check_value($roleUpsert['status'] === 201, 'Existing user role could not be upserted.');
    $roleRead = $admin->request('GET', '/data/user_roles?filter[user_id][eq]=' . rawurlencode($ids['viewer']));
    check_value(count($roleRead['body']['data']) === 1 && $roleRead['body']['data'][0]['role'] === 'manager', 'Role upsert created a duplicate or wrong role.');
    $admin->request('POST', '/data/user_roles', ['user_id' => $ids['viewer'], 'role' => 'viewer']);

    $subscriptionUpdate = $admin->request('PATCH', '/data/user_subscriptions?filter[user_id][eq]=' . rawurlencode($ids['viewer']), ['current_period_end' => '2027-01-05T07:30:00.000Z']);
    check_value($subscriptionUpdate['status'] === 200, 'Subscription ISO renewal date failed.');

    $passwordChange = $viewer->request('POST', '/auth/change-password', ['password' => 'NewViewerPass!234']);
    check_value($passwordChange['status'] === 200, 'Authenticated password change failed.');
    $viewer->request('POST', '/auth/logout', []);
    $viewer->session();
    $oldLogin = $viewer->request('POST', '/auth/login', ['email' => 'viewer@example.test', 'password' => 'ViewerPass!234']);
    check_value($oldLogin['status'] === 401, 'Old password still worked after a password change.');
    $newLogin = $viewer->request('POST', '/auth/login', ['email' => 'viewer@example.test', 'password' => 'NewViewerPass!234']);
    check_value($newLogin['status'] === 200, 'New password did not work after a password change.');

    $resetToken = create_auth_token($ids['viewer'], 'password_reset', 3600);
    $reset = $viewer->request('POST', '/auth/reset-password', ['token' => $resetToken, 'password' => 'ResetViewerPass!234']);
    check_value($reset['status'] === 200, 'One-time password reset failed.');
    $resetReuse = $viewer->request('POST', '/auth/reset-password', ['token' => $resetToken, 'password' => 'AnotherPass!234']);
    check_value($resetReuse['status'] === 400, 'Password reset token could be reused.');

    $verifyId = new_id();
    $pdo->prepare('INSERT INTO users (id, email, password_hash, status) VALUES (?, ?, ?, ?)')
        ->execute([$verifyId, 'verify@example.test', password_hash('VerifyPass!234', PASSWORD_DEFAULT), 'pending']);
    $pdo->prepare('INSERT INTO profiles (id, user_id, full_name, email) VALUES (?, ?, ?, ?)')->execute([new_id(), $verifyId, 'Verify User', 'verify@example.test']);
    $verifyToken = create_auth_token($verifyId, 'verify_email', 3600);
    $verify = $anonymous->request('GET', '/auth/verify?token=' . rawurlencode($verifyToken), null, false);
    check_value($verify['status'] === 302, 'Email verification did not redirect.');
    $verified = $pdo->prepare('SELECT email_verified_at, status FROM users WHERE id = ?');
    $verified->execute([$verifyId]);
    $verifiedRow = $verified->fetch();
    check_value($verifiedRow['status'] === 'active' && $verifiedRow['email_verified_at'] !== null, 'Email verification did not activate the account.');

    $deleted = $viewer->request('DELETE', '/data/websites?filter[id][eq]=' . rawurlencode($websiteId));
    check_value($deleted['status'] === 200, 'Viewer could not delete an owned website.');
    $unknown = $viewer->request('GET', '/data/not_a_table');
    check_value($unknown['status'] === 404, 'Unknown data collection was exposed.');

    fwrite(STDOUT, "HTTP API integration checks passed ({$assertions} assertions).\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'HTTP API integration test failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    $cleanup();
}
