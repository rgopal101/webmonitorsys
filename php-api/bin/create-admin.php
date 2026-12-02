<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$admins = (int) db()->query("SELECT COUNT(*) FROM user_roles WHERE role = 'admin'")->fetchColumn();
if ($admins > 0) {
    fwrite(STDERR, "An administrator already exists.\n");
    exit(1);
}
$read = static function (string $prompt): string {
    fwrite(STDOUT, $prompt);
    return trim((string) fgets(STDIN));
};
$email = strtolower($read('Admin email: '));
$name = $read('Admin full name: ');
fwrite(STDOUT, 'Admin password (input hidden): ');
$canHide = function_exists('shell_exec') && getenv('SHELL') !== false;
if ($canHide) @shell_exec('stty -echo 2>/dev/null');
$password = trim((string) fgets(STDIN));
if ($canHide) {
    @shell_exec('stty echo 2>/dev/null');
    fwrite(STDOUT, PHP_EOL);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
    fwrite(STDERR, "Use a valid email address and a password of at least 12 characters.\n");
    exit(1);
}
$pdo = db();
$pdo->beginTransaction();
try {
    $userId = new_id();
    $now = now_utc();
    $end = gmdate('Y-m-d H:i:s', time() + 15 * 86400);
    $pdo->prepare('INSERT INTO users (id, email, password_hash, email_verified_at, status) VALUES (?, ?, ?, ?, ?)')
        ->execute([$userId, $email, password_hash($password, PASSWORD_DEFAULT), $now, 'active']);
    $pdo->prepare('INSERT INTO profiles (id, user_id, full_name, email) VALUES (?, ?, ?, ?)')->execute([new_id(), $userId, $name, $email]);
    $pdo->prepare('INSERT INTO user_roles (id, user_id, role) VALUES (?, ?, ?)')->execute([new_id(), $userId, 'admin']);
    $pdo->prepare('INSERT INTO user_subscriptions (id, user_id, plan, max_domains, max_emails, status, current_period_start, current_period_end) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([new_id(), $userId, 'free', 1, 1, 'trialing', $now, $end]);
    $pdo->commit();
    fwrite(STDOUT, "Administrator account created. Sign in at /login.\n");
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, "Could not create the administrator: " . $error->getMessage() . "\n");
    exit(1);
}