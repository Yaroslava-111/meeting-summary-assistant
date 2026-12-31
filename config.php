<?php
/**
 * Конфигурация приложения.
 * Ключ и folderId берутся из переменных окружения или из файла .env
 * рядом с этим файлом. В браузер секреты не попадают.
 */

declare(strict_types=1);

function env_load(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$name, $value] = explode('=', $line, 2);
        $name  = trim($name);
        $value = trim($value);

        // Снять кавычки, если они есть
        if (strlen($value) > 1 && (
            ($value[0] === '"' && str_ends_with($value, '"')) ||
            ($value[0] === "'" && str_ends_with($value, "'"))
        )) {
            $value = substr($value, 1, -1);
        }

        if (getenv($name) === false) {
            putenv($name . '=' . $value);
        }
    }
}

env_load(__DIR__ . '/.env');

return [
    // Yandex AI Studio, OpenAI-совместимый интерфейс
    'yandex' => [
        'base_url'  => getenv('YANDEX_BASE_URL') ?: 'https://ai.api.cloud.yandex.net/v1',
        'api_key'   => getenv('YANDEX_API_KEY') ?: '',
        'folder_id' => getenv('YANDEX_FOLDER_ID') ?: '',
        // Полный URI модели. Точный идентификатор Qwen смотрите в каталоге
        // AI Studio, например: gpt://<folderId>/qwen/qwen3-235b-a22b-instruct-2507
        'model'     => getenv('YANDEX_MODEL') ?: '',
        'timeout'   => (int) (getenv('YANDEX_TIMEOUT') ?: 90),
    ],

    // Генерация модели, если не задана явно
    'generation' => [
        'temperature'     => 0.2,
        'max_tokens'      => 4000,
        'stream'          => false,
    ],

    // Ограничения на вход
    'limits' => [
        'max_transcript_chars' => 200000,
        'warn_transcript_chars' => 40000,
    ],

    // Хранилище истории
    'db_path' => __DIR__ . '/data/history.sqlite',
];