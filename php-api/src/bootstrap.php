<?php
declare(strict_types=1);

date_default_timezone_set('UTC');

function load_environment(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;
    $file = dirname(__DIR__) . '/.env';
    if (!is_file($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim(trim($value), "\"'");
        if ($key !== '' && getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

function env_value(string $key, string $default = ''): string
{
    load_environment();
    $value = getenv($key);
    return $value === false ? $default : $value;
}

function app_url(): string
{
    return rtrim(env_value('APP_URL', ''), '/');
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $host = env_value('DB_HOST', '127.0.0.1');
    $port = env_value('DB_PORT', '3306');
    $name = env_value('DB_NAME', 'isitonline');
    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    $pdo = new PDO($dsn, env_value('DB_USER'), env_value('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('isitonline_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => filter_var(env_value('SESSION_COOKIE_SECURE', 'true'), FILTER_VALIDATE_BOOLEAN),
        'httponly' => true,
        'samesite' => env_value('SESSION_COOKIE_SAMESITE', 'Lax'),
    ]);
    session_start();
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function cors_headers(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = env_value('API_ALLOWED_ORIGIN', '');
    if ($origin !== '' && $allowed !== '' && hash_equals($allowed, $origin)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
    header('Access-Control-Allow-Methods: GET, POST, PATCH, DELETE, OPTIONS');
}

function send_json(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function request_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        send_json(['error' => ['message' => 'Request body must be valid JSON.']], 400);
    }
    return $decoded;
}

function fail(string $message, int $status = 400): never
{
    send_json(['error' => ['message' => $message]], $status);
}

function new_id(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function current_user(): ?array
{
    start_app_session();
    $userId = $_SESSION['user_id'] ?? null;
    if (!is_string($userId) || $userId === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT u.id, u.email, u.status, u.email_verified_at, p.full_name, r.role FROM users u LEFT JOIN profiles p ON p.user_id = u.id LEFT JOIN user_roles r ON r.user_id = u.id WHERE u.id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row || $row['status'] !== 'active' || empty($row['email_verified_at'])) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        return null;
    }
    return [
        'id' => $row['id'],
        'email' => $row['email'],
        'role' => $row['role'] ?? 'viewer',
        'user_metadata' => ['full_name' => $row['full_name'] ?? ''],
    ];
}

function require_user(): array
{
    $user = current_user();
    if (!$user) {
        fail('Please sign in to continue.', 401);
    }
    return $user;
}

function require_roles(array $roles): array
{
    $user = require_user();
    if (!in_array($user['role'], $roles, true)) {
        fail('You do not have permission to do that.', 403);
    }
    return $user;
}

function require_csrf(): void
{
    start_app_session();
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($provided) || !hash_equals((string) ($_SESSION['csrf'] ?? ''), $provided)) {
        fail('Your session expired. Refresh the page and try again.', 419);
    }
}

function csrf_token(): string
{
    start_app_session();
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf'];
}

function user_for_session(string $userId): ?array
{
    $stmt = db()->prepare('SELECT u.id, u.email, u.status, u.email_verified_at, p.full_name, r.role FROM users u LEFT JOIN profiles p ON p.user_id = u.id LEFT JOIN user_roles r ON r.user_id = u.id WHERE u.id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row || $row['status'] !== 'active' || empty($row['email_verified_at'])) {
        return null;
    }
    return [
        'id' => $row['id'],
        'email' => $row['email'],
        'role' => $row['role'] ?? 'viewer',
        'user_metadata' => ['full_name' => $row['full_name'] ?? ''],
    ];
}

function escape_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function setting_value(string $key, string $fallback = ''): string
{
    $stmt = db()->prepare('SELECT setting_value FROM site_settings WHERE setting_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return is_string($value) ? $value : $fallback;
}

function smtp_settings(): ?array
{
    $row = db()->query('SELECT * FROM smtp_settings ORDER BY created_at ASC LIMIT 1')->fetch();
    return $row ?: null;
}

function send_mail(string $to, string $subject, string $html): void
{
    $settings = smtp_settings();
    if (!$settings || !filter_var($settings['email'], FILTER_VALIDATE_EMAIL) || $settings['password'] === '') {
        throw new RuntimeException('Email delivery is not configured in Admin Settings.');
    }
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Install the PHP mail package by running composer install in the PHP API folder.');
    }
    require_once $autoload;
    $mailer = new PHPMailer\PHPMailer\PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host = (string) $settings['host'];
    $mailer->Port = (int) $settings['port'];
    $mailer->SMTPAuth = true;
    $mailer->Username = (string) $settings['email'];
    $mailer->Password = (string) $settings['password'];
    $mailer->SMTPSecure = strtolower((string) $settings['encryption']) === 'ssl'
        ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
        : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Timeout = 15;
    $mailer->CharSet = 'UTF-8';
    $mailer->setFrom((string) $settings['email'], 'Isitonlineornot');
    foreach (array_filter(array_map('trim', explode(',', $to))) as $address) {
        if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
            $mailer->addAddress($address);
        }
    }
    if (count($mailer->getToAddresses()) === 0) {
        throw new RuntimeException('No valid recipient email address was provided.');
    }
    $mailer->isHTML(true);
    $mailer->Subject = $subject;
    $mailer->Body = $html;
    $mailer->AltBody = trim(strip_tags(str_replace(['</p>', '<br>', '<br/>'], "\n", $html)));
    $mailer->send();
}

function email_shell(string $title, string $body, string $buttonLabel, string $buttonUrl): string
{
    $logo = setting_value('logo_url');
    $logoMarkup = $logo !== ''
        ? '<img src="' . escape_html($logo) . '" alt="Isitonlineornot" style="height:48px;width:auto;max-width:220px;object-fit:contain">'
        : '<strong>Isitonlineornot</strong>';
    return '<!doctype html><html><body style="margin:0;background:#f3f5f7;font-family:Arial,sans-serif;color:#14202b"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 12px"><table role="presentation" width="600" style="max-width:600px;background:#fff;border:1px solid #e1e6eb;border-radius:8px" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px;border-bottom:1px solid #e1e6eb">' . $logoMarkup . '</td></tr><tr><td style="padding:28px"><h1 style="font-size:22px;margin:0 0 16px">' . escape_html($title) . '</h1><div style="font-size:15px;line-height:1.6">' . $body . '</div><p style="margin:26px 0 8px"><a href="' . escape_html($buttonUrl) . '" style="display:inline-block;background:#087f8c;color:#fff;text-decoration:none;padding:12px 20px;border-radius:5px;font-weight:bold">' . escape_html($buttonLabel) . '</a></p><p style="font-size:12px;color:#637381;word-break:break-all">If the button does not work, copy this link: ' . escape_html($buttonUrl) . '</p></td></tr><tr><td style="padding:18px 28px;background:#f7f9fa;color:#637381;font-size:12px;text-align:center">Isitonlineornot · Website Monitoring Tool</td></tr></table></td></tr></table></body></html>';
}

function random_token(): string
{
    return bin2hex(random_bytes(32));
}

function create_auth_token(string $userId, string $type, int $ttlSeconds): string
{
    $token = random_token();
    $stmt = db()->prepare('INSERT INTO auth_tokens (id, user_id, token_hash, token_type, expires_at) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([new_id(), $userId, hash('sha256', $token), $type, gmdate('Y-m-d H:i:s', time() + $ttlSeconds)]);
    return $token;
}

function log_activity(?string $websiteId, string $eventType, string $message): void
{
    $stmt = db()->prepare('INSERT INTO activity_logs (id, website_id, event_type, message) VALUES (?, ?, ?, ?)');
    $stmt->execute([new_id(), $websiteId, $eventType, $message]);
}