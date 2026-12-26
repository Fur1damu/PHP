<?php
declare(strict_types=1);

use Worktime\Http;
use Worktime\Problem;

ini_set('display_errors', '0');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

try {
    require dirname(__DIR__) . '/bootstrap.php';
    [$db, $clock, $calendar, $config] = application();
    if ($config['secure']) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    (new Http($db, $clock, $calendar, $config))->dispatch();
} catch (Throwable $error) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $status = $error instanceof Problem ? $error->status : 500;
    if ($status >= 500) {
        error_log((string)$error);
    }
    http_response_code($status);
    $message = $error instanceof Problem ? $error->getMessage() : 'Не удалось обработать запрос.';
    if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === '/timer') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        $location = $error instanceof Problem ? $error->location : null;
        require dirname(__DIR__) . '/views/error.php';
    }
}
