<?php
/**
 * Общий bootstrap для всех эндпоинтов API.
 * Загружает конфиг, открывает БД, задаёт заголовки и общие хелперы.
 */

declare(strict_types=1);

const BASE_PATH = __DIR__ . '/..';

$config = require BASE_PATH . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/**
 * Ответ с кодом и выходом.
 */
function respond(mixed $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Ошибка с кодом и выходом.
 */
function fail(string $message, int $status = 400): never
{
    respond(['error' => $message], $status);
}

/**
 * Прочитать и распарсить JSON-тело запроса.
 */
function read_json_body(): array
{
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);

    if (!is_array($data)) {
        fail('Тело запроса должно быть корректным JSON: ' . json_last_error_msg(), 400);
    }

    return $data;
}

/**
 * Только POST для эндпоинтов, которые меняют состояние.
 */
function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        fail('Метод не поддерживается', 405);
    }
}

/**
 * Открыть БД истории и при необходимости создать схему.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    global $config;

    $dir = dirname($config['db_path']);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $pdo = new PDO('sqlite:' . $config['db_path'], null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');

    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS meetings (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            title       TEXT    NOT NULL,
            transcript  TEXT    NOT NULL,
            summary     TEXT    NOT NULL DEFAULT '',
            decisions   TEXT    NOT NULL DEFAULT '[]',
            tasks       TEXT    NOT NULL DEFAULT '[]',
            model       TEXT    NOT NULL DEFAULT '',
            created_at  TEXT    NOT NULL DEFAULT (datetime('now'))
        )
    SQL);

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_meetings_created_at ON meetings(created_at DESC)');

    return $pdo;
}

/**
 * Сформировать заголовок встречи из первых строк транскрипта.
 */
function make_title(string $transcript): string
{
    $lines = preg_split('/\r\n|\r|\n/', trim($transcript)) ?: [];

    foreach ($lines as $line) {
        $line = trim(preg_replace('/^\s*[-*•]\s*/u', '', $line) ?? '');
        if ($line === '') {
            continue;
        }

        // Отбросить служебные префиксы вида "Участник:"
        $line = preg_replace('/^[\w\s.\-]{1,40}:\s*/u', '', $line) ?? $line;
        $line = trim($line);

        if ($line !== '') {
            return mb_substr($line, 0, 80);
        }
    }

    return 'Встреча без названия';
}