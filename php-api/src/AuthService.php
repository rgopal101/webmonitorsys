<?php
declare(strict_types=1);

function auth_signup(array $body): array
{
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    $password = (string) ($body['password'] ?? '');
    $meta = $body['options']['data'] ?? [];
    $fullName = trim((string) ($meta['full_name'] ?? $body['fullName'] ?? $body['full_name'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        fail('Enter a valid email address.');
    }
    if (strlen($password) < 6) {
        fail('Password must be at least 6 characters.');
    }
    if (strlen($fullName) > 100) {
        fail('Full name must be 100 characters or fewer.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $check = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $check->execute([$email]);
        if ($check->fetch()) {
            $pdo->rollBack();
            fail('An account with this email already exists.', 409);
        }
        $userId = new_id();
        $now = now_utc();
        $end = gmdate('Y-m-d H:i:s', time() + 15 * 86400);
        $pdo->prepare('INSERT INTO users (id, email, password_hash, status) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $email, password_hash($password, PASSWORD_DEFAULT), 'pending']);
        $pdo->prepare('INSERT INTO profiles (id, user_id, full_name, email) VALUES (?, ?, ?, ?)')
            ->execute([new_id(), $userId, $fullName, $email]);
        $pdo->prepare('INSERT INTO user_roles (id, user_id, role) VALUES (?, ?, ?)')
            ->execute([new_id(), $userId, 'viewer']);
        $pdo->prepare('INSERT INTO user_subscriptions (id, user_id, plan, max_domains, max_emails, status, current_period_start, current_period_end) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([new_id(), $userId, 'free', 1, 1, 'trialing', $now, $end]);

        $token = create_auth_token($userId, 'verify_email', 86400);
        $verifyUrl = app_url() . '/api/auth/verify?token=' . rawurlencode($token);
        $bodyHtml = '<p>Hi ' . escape_html($fullName !== '' ? $fullName : $email) . ',</p><p>Please verify your email address to activate your account.</p>';
        send_mail($email, 'Verify your Isitonlineornot email', email_shell('Verify your email', $bodyHtml, 'Verify email', $verifyUrl));
        $pdo->commit();
        return ['user' => ['id' => $userId, 'email' => $email, 'user_metadata' => ['full_name' => $fullName]], 'session' => null];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function auth_login(array $body): array
{
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    $password = (string) ($body['password'] ?? '');
    $bucket = hash('sha256', strtolower((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')) . '|' . $email);
    $pdo = db();
    $pdo->prepare('INSERT IGNORE INTO login_rate_limits (bucket_hash, attempts, window_started_at) VALUES (?, 0, UTC_TIMESTAMP())')->execute([$bucket]);
    $rate = $pdo->prepare('SELECT attempts, window_started_at, blocked_until FROM login_rate_limits WHERE bucket_hash = ? LIMIT 1');
    $rate->execute([$bucket]);
    $rateRow = $rate->fetch();
    if ($rateRow && !empty($rateRow['blocked_until']) && strtotime((string) $rateRow['blocked_until']) > time()) {
        fail('Too many sign-in attempts. Please wait 15 minutes and try again.', 429);
    }
    $stmt = db()->prepare('SELECT id, password_hash, status, email_verified_at FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($password, (string) $row['password_hash'])) {
        $window = $rateRow && strtotime((string) $rateRow['window_started_at']) > time() - 900;
        $attempts = $window ? (int) $rateRow['attempts'] + 1 : 1;
        $blockedUntil = $attempts >= 8 ? gmdate('Y-m-d H:i:s', time() + 900) : null;
        $pdo->prepare('UPDATE login_rate_limits SET attempts = ?, window_started_at = ?, blocked_until = ? WHERE bucket_hash = ?')
            ->execute([$attempts, $window ? $rateRow['window_started_at'] : now_utc(), $blockedUntil, $bucket]);
        if ($attempts >= 8) fail('Too many sign-in attempts. Please wait 15 minutes and try again.', 429);
        fail('Email or password is incorrect.', 401);
    }
    if (empty($row['email_verified_at'])) {
        fail('Please verify your email before signing in.', 403);
    }
    if ($row['status'] !== 'active') {
        fail('This account is disabled. Contact an administrator.', 403);
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = $row['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE login_rate_limits SET attempts = 0, window_started_at = UTC_TIMESTAMP(), blocked_until = NULL WHERE bucket_hash = ?')->execute([$bucket]);
    $user = user_for_session((string) $row['id']);
    return ['user' => $user, 'session' => ['user' => $user], 'csrf_token' => csrf_token()];
}

function auth_logout(): array
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
    return ['success' => true];
}

function auth_verify_email(string $token): never
{
    if ($token === '' || strlen($token) > 128) {
        http_response_code(400);
        echo 'This verification link is invalid or has expired.';
        exit;
    }
    $pdo = db();
    $stmt = $pdo->prepare("SELECT id, user_id FROM auth_tokens WHERE token_hash = ? AND token_type = 'verify_email' AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() LIMIT 1");
    $stmt->execute([hash('sha256', $token)]);
    $record = $stmt->fetch();
    if (!$record) {
        http_response_code(400);
        echo 'This verification link is invalid or has expired.';
        exit;
    }
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$record['id']]);
    $pdo->prepare('UPDATE users SET email_verified_at = UTC_TIMESTAMP(), status = \'active\' WHERE id = ?')->execute([$record['user_id']]);
    $pdo->commit();
    header('Location: ' . app_url() . '/login?verified=true', true, 302);
    exit;
}

function auth_forgot_password(array $body): array
{
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail('Enter a valid email address.');
    }
    $stmt = db()->prepare("SELECT id FROM users WHERE email = ? AND status = 'active' AND email_verified_at IS NOT NULL LIMIT 1");
    $stmt->execute([$email]);
    $userId = $stmt->fetchColumn();
    if ($userId) {
        $token = create_auth_token((string) $userId, 'password_reset', 3600);
        $resetUrl = app_url() . '/reset-password?token=' . rawurlencode($token);
        $bodyHtml = '<p>We received a request to change the password for ' . escape_html($email) . '.</p><p>This one-time link expires in one hour.</p>';
        send_mail($email, 'Reset your Isitonlineornot password', email_shell('Reset your password', $bodyHtml, 'Set new password', $resetUrl));
    }
    return ['success' => true, 'message' => 'If an active account exists for that email, a reset link has been sent.'];
}

function auth_reset_password(array $body): array
{
    $token = (string) ($body['token'] ?? '');
    $password = (string) ($body['password'] ?? '');
    if (strlen($password) < 6) {
        fail('Password must be at least 6 characters.');
    }
    if ($token === '' || strlen($token) > 128) {
        fail('The reset link is invalid or has expired.', 400);
    }
    $pdo = db();
    $stmt = $pdo->prepare("SELECT id, user_id FROM auth_tokens WHERE token_hash = ? AND token_type = 'password_reset' AND used_at IS NULL AND expires_at > UTC_TIMESTAMP() LIMIT 1");
    $stmt->execute([hash('sha256', $token)]);
    $record = $stmt->fetch();
    if (!$record) {
        fail('The reset link is invalid or has expired.', 400);
    }
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $record['user_id']]);
    $pdo->prepare('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$record['id']]);
    $pdo->prepare("UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND token_type = 'password_reset' AND used_at IS NULL")
        ->execute([$record['user_id']]);
    $pdo->commit();
    return ['success' => true];
}

function auth_change_password(array $body): array
{
    $user = require_user();
    $password = (string) ($body['password'] ?? '');
    if (strlen($password) < 6) {
        fail('Password must be at least 6 characters.');
    }
    db()->prepare('UPDATE users SET password_hash = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    return ['success' => true];
}