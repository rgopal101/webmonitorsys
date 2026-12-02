<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once dirname(__DIR__) . '/src/AuthService.php';
require_once dirname(__DIR__) . '/src/DataService.php';
require_once dirname(__DIR__) . '/src/Integrations.php';

cors_headers();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    if (str_starts_with($path, '/api/')) $path = substr($path, 4);
    elseif ($path === '/api') $path = '/';
    $path = '/' . trim($path, '/');

    if ($method === 'GET' && $path === '/health') {
        db()->query('SELECT 1');
        send_json(['status' => 'ok', 'service' => 'isitonline-php-api']);
    }
    if ($method === 'GET' && $path === '/auth/session') {
        $user = current_user();
        send_json(['session' => $user ? ['user' => $user] : null, 'user' => $user, 'csrf_token' => csrf_token()]);
    }
    if ($method === 'GET' && $path === '/auth/verify') {
        auth_verify_email((string) ($_GET['token'] ?? ''));
    }

    if (in_array($method, ['POST', 'PATCH', 'DELETE'], true)) require_csrf();

    if ($method === 'POST' && $path === '/auth/signup') {
        send_json(['data' => auth_signup(request_json()), 'error' => null], 201);
    }
    if ($method === 'POST' && $path === '/auth/login') {
        send_json(['data' => auth_login(request_json()), 'error' => null]);
    }
    if ($method === 'POST' && $path === '/auth/logout') {
        send_json(['data' => auth_logout(), 'error' => null]);
    }
    if ($method === 'POST' && $path === '/auth/forgot-password') {
        send_json(['data' => auth_forgot_password(request_json()), 'error' => null]);
    }
    if ($method === 'POST' && $path === '/auth/reset-password') {
        send_json(['data' => auth_reset_password(request_json()), 'error' => null]);
    }
    if ($method === 'POST' && $path === '/auth/change-password') {
        send_json(['data' => auth_change_password(request_json()), 'error' => null]);
    }

    if (preg_match('#^/data/([a-z_]+)$#', $path, $match) === 1) {
        handle_data_request($match[1], $method, current_user() ?? []);
    }
    if (preg_match('#^/functions/([a-z-]+)$#', $path, $match) === 1 && $method === 'POST') {
        send_json(['data' => handle_function($match[1], request_json()), 'error' => null]);
    }
    if ($path === '/uploads' && $method === 'POST') {
        require_roles(['admin']);
        if (!isset($_FILES['file']) || !is_array($_FILES['file']) || ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            fail('Choose an image file to upload.', 400);
        }
        $file = $_FILES['file'];
        $maxBytes = (int) env_value('UPLOAD_MAX_BYTES', '5242880');
        if ((int) $file['size'] <= 0 || (int) $file['size'] > $maxBytes) fail('The image exceeds the upload size limit.', 413);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name']);
        $extensions = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico', 'image/svg+xml' => 'svg'];
        if (!is_string($mime) || !isset($extensions[$mime])) fail('Only PNG, JPG, WEBP, GIF, ICO, or SVG images are allowed.', 415);
        if ($mime === 'image/svg+xml') {
            $svg = file_get_contents((string) $file['tmp_name']);
            if (!is_string($svg) || preg_match('/<script|onload\s*=|javascript:/i', $svg)) fail('This SVG contains unsupported active content.', 415);
        }
        $storage = dirname(__DIR__) . '/storage/uploads';
        if (!is_dir($storage) && !mkdir($storage, 0750, true) && !is_dir($storage)) fail('Upload storage is unavailable.', 500);
        $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        if (!move_uploaded_file((string) $file['tmp_name'], $storage . '/' . $filename)) fail('The image could not be saved.', 500);
        send_json(['data' => ['path' => $filename], 'error' => null], 201);
    }
    if ($method === 'GET' && preg_match('#^/uploads/([a-f0-9]{32}\.(?:png|jpg|webp|gif|ico|svg))$#i', $path, $match) === 1) {
        $filePath = dirname(__DIR__) . '/storage/uploads/' . $match[1];
        if (!is_file($filePath)) fail('Image not found.', 404);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath) ?: 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=86400');
        readfile($filePath);
        exit;
    }

    fail('API endpoint not found.', 404);
} catch (Throwable $error) {
    $status = (int) $error->getCode();
    if ($status < 400 || $status > 599) $status = 500;
    error_log('PHP API error [' . $status . ']: ' . $error->getMessage());
    $message = $status < 500 ? $error->getMessage() : 'The API could not complete this request. Check the server error log.';
    send_json(['error' => ['message' => $message]], $status);
}