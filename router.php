<?php
/**
 * Роутер для встроенного сервера PHP.
 *
 * Запуск из корня проекта:
 *
 *   php -S localhost:8000 -t public router.php
 *
 * Флаг -t public задаёт docroot, поэтому styles.css и app.js отдаёт сам сервер.
 * Этот файл перехватывает только запросы к /api/*, остальное отдаёт сервер.
 * На Apache/Nginx роутер не нужен: корнем сайта ставится public/.
 */

declare(strict_types=1);

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (!preg_match('#^/api/([a-z]+)$#', $uri, $matches)) {
    // Не API — отдаём как есть встроенному серверу
    return false;
}

$script = __DIR__ . '/api/' . $matches[1] . '.php';

if (!is_file($script)) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Эндпоинт не найден'], JSON_UNESCAPED_UNICODE);

    return true;
}

require $script;

return true;