<?php
/**
 * POST /api/summary.php
 * Принимает транскрипт встречи, отправляет его в Qwen через Yandex AI Studio,
 * сохраняет результат в историю и возвращает его клиенту.
 *
 * Тело запроса: { "transcript": "текст встречи", "title": "необязательно" }
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

require_method('POST');

$body = read_json_body();

$rawTranscript = $body['transcript'] ?? null;

if ($rawTranscript !== null && !is_string($rawTranscript)) {
    fail('Поле transcript должно быть строкой', 400);
}

$transcript = trim((string) $rawTranscript);

if ($transcript === '') {
    fail('Поле transcript обязательно', 400);
}

if (mb_strlen($transcript) < 40) {
    fail('Транскрипт слишком короткий, чтобы извлечь из него итоги', 400);
}

$maxChars = (int) $config['limits']['max_transcript_chars'];
if (mb_strlen($transcript) > $maxChars) {
    fail('Транскрипт длиннее ' . $maxChars . ' символов', 413);
}

$yandex = $config['yandex'];

if ($yandex['api_key'] === '' || $yandex['folder_id'] === '') {
    fail('Не заданы YANDEX_API_KEY или YANDEX_FOLDER_ID в .env', 500);
}

$model = resolve_model($yandex);

// Если модель не найдена в каталоге — перебираем доступные Qwen
$attempts = [$model];
foreach (fallback_models($yandex['folder_id']) as $candidate) {
    if (!in_array($candidate, $attempts, true)) {
        $attempts[] = $candidate;
    }
}

$result     = null;
$usedModel  = $model;
$lastStatus = 0;
$lastError  = '';

foreach ($attempts as $candidate) {
    $outcome = try_model($transcript, $candidate, $yandex, $config['generation']);

    if ($outcome['ok']) {
        $result    = $outcome['data'];
        $usedModel = $candidate;
        break;
    }

    $lastStatus = $outcome['status'];
    $lastError  = $outcome['error'];

    // Смысл повторять есть только если модель не найдена (400/404)
    if (!in_array($lastStatus, [400, 404], true)) {
        break;
    }
}

if ($result === null) {
    fail(
        'Модель «' . $model . '» недоступна (HTTP ' . $lastStatus . '): ' . $lastError
        . '. Проверьте YANDEX_MODEL — список доступных: php list-models.php',
        502
    );
}

$model = $usedModel;

$title = is_string($body['title'] ?? null) ? trim($body['title']) : '';
if ($title === '') {
    $title = (string) ($result['title'] ?? '');
}
if ($title === '') {
    $title = make_title($transcript);
}

$decisions = $result['decisions'] ?? [];
$tasks     = normalize_tasks($result['tasks'] ?? []);
$summary   = (string) ($result['summary'] ?? '');

if (!is_array($decisions)) {
    $decisions = [];
}

$stmt = db()->prepare(<<<SQL
    INSERT INTO meetings (title, transcript, summary, decisions, tasks, model)
    VALUES (:title, :transcript, :summary, :decisions, :tasks, :model)
SQL);

$stmt->execute([
    ':title'      => $title,
    ':transcript' => $transcript,
    ':summary'    => $summary,
    ':decisions'  => json_encode($decisions, JSON_UNESCAPED_UNICODE),
    ':tasks'      => json_encode($tasks, JSON_UNESCAPED_UNICODE),
    ':model'      => $model,
]);

$id = (int) db()->lastInsertId();

respond([
    'id'         => $id,
    'title'      => $title,
    'summary'    => $summary,
    'decisions'  => array_values($decisions),
    'tasks'      => array_values($tasks),
    'model'      => $model,
    'created_at' => db()->query('SELECT created_at FROM meetings WHERE id = ' . $id)->fetchColumn(),
], 201);

/**
 * Привести список задач к ожидаемому виду.
 *
 * Модель иногда пишет срок в заголовок вместо поля due — вытаскиваем его обратно.
 */
function normalize_tasks(mixed $tasks): array
{
    if (!is_array($tasks)) {
        return [];
    }

    $result = [];

    foreach ($tasks as $task) {
        if (!is_array($task)) {
            continue;
        }

        $title = trim((string) ($task['title'] ?? ''));

        if ($title === '') {
            continue;
        }

        $due = trim((string) ($task['due'] ?? ''));

        if ($due === '' || strtolower($due) === 'null') {
            $extracted = extract_due_from_title($title);

            if ($extracted !== null) {
                $due   = $extracted['date'];
                $title = $extracted['title'];
            }
        }

        $result[] = [
            'title'    => $title,
            'owner'    => nullable_string($task['owner'] ?? null),
            'due'      => normalize_due($due),
            'priority' => normalize_priority($task['priority'] ?? null),
        ];
    }

    return $result;
}

/**
 * Привести срок к YYYY-MM-DD.
 *
 * Модель иногда ставит прошедший год — сдвигаем на ближайший будущий,
 * иначе задача с дедлайном в прошлом выглядит бессмысленно.
 */
function normalize_due(string $due): ?string
{
    $due = parse_russian_date($due);

    if ($due === null) {
        return null;
    }

    $timestamp = strtotime($due . ' 00:00:00');

    if ($timestamp === false) {
        return $due;
    }

    // Допуск в 3 дня: свежая дата не считается прошедшей из-за часового пояса
    if ($timestamp >= time() - 3 * 86400) {
        return $due;
    }

    [$year, $month, $day] = array_map('intval', explode('-', $due));

    return sprintf('%04d-%02d-%02d', $year + 1, $month, $day);
}

/**
 * Достать срок из заголовка вида «Дописать тесты (срок — 28 января)».
 *
 * @return array{title: string, date: string}|null
 */
function extract_due_from_title(string $title): ?array
{
    $patterns = [
        // Явное «срок — 28 января»
        '/\s*[\(\[]\s*срок\s*[:—-]\s*([^)\]]+?)\s*[\)\]]/iu',
        // «до 31 января», «к 28 января»
        '/\s*[,;.]?\s*\b(?:до|к|в течение)\s+(\d{1,2}\s+[а-яё]+(?:\s+\d{4})?)/iu',
    ];

    foreach ($patterns as $pattern) {
        if (!preg_match($pattern, $title, $matches)) {
            continue;
        }

        $date = parse_russian_date($matches[1]);

        if ($date === null) {
            continue;
        }

        $cleaned = trim(preg_replace($pattern, '', $title) ?? $title, " \t,;.-–—");

        return ['title' => $cleaned !== '' ? $cleaned : $title, 'date' => $date];
    }

    return null;
}

/**
 * Разобрать русскую дату в YYYY-MM-DD.
 */
function parse_russian_date(string $text): ?string
{
    $months = [
        'январ' => 1,  'феврал' => 2,  'март'   => 3,  'апрел' => 4,
        'май'   => 5,   'мая'    => 5,  'июн'   => 6,   'июл'  => 7,
        'август'=> 8,   'сентяб' => 9,  'октябр'=> 10,  'ноябр'=> 11,
        'декабр'=> 12,
    ];

    $text = trim(mb_strtolower($text));

    if ($text === '') {
        return null;
    }

    // Уже ISO-формат
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m)) {
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
    }

    if (!preg_match('/(\d{1,2})\s*\.?\s*([а-яё]+)\.?\s*(\d{4})?/u', $text, $m)) {
        return null;
    }

    $day   = (int) $m[1];
    $month = 0;
    $word  = $m[2];

    foreach ($months as $prefix => $number) {
        if (str_starts_with($word, $prefix)) {
            $month = $number;
            break;
        }
    }

    if ($month === 0) {
        return null;
    }

    $year = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : (int) date('Y');

    // Дата уже прошла в этом году — Likely следующий год
    if (!isset($m[3])) {
        $candidate = mktime(0, 0, 0, $month, $day, $year);
        if ($candidate !== false && $candidate < time()) {
            $year++;
        }
    }

    return checkdate($month, $day, $year)
        ? sprintf('%04d-%02d-%02d', $year, $month, $day)
        : null;
}

/**
 * Нормализовать приоритет к high | medium | low | null.
 */
function normalize_priority(mixed $value): ?string
{
    $value = strtolower(trim((string) $value));

    return in_array($value, ['high', 'medium', 'low'], true) ? $value : null;
}

/**
 * Строка или null, если значения нет.
 */
function nullable_string(mixed $value): ?string
{
    $value = trim((string) $value);

    return ($value === '' || strtolower($value) === 'null') ? null : $value;
}

/**
 * Собрать URI модели.
 *
 * YANDEX_MODEL может быть задан тремя способами:
 *   - полным URI:            gpt://<folderId>/qwen4-35b-a3b/latest
 *   - с плейсхолдером:       gpt://YOUR_FOLDER_ID/qwen4-35b-a3b/latest  (подставляем folderId)
 *   - коротким именем:       qwen4-35b-a3b/latest
 * В последнем случае folderId подставляется автоматически.
 */
function resolve_model(array $yandex): string
{
    $folderId = $yandex['folder_id'];
    $model    = trim($yandex['model']);

    if ($model === '') {
        return 'gpt://' . $folderId . '/qwen4-35b-a3b/latest';
    }

    // Заглушка из .env.example
    if (stripos($model, 'YOUR_FOLDER_ID') !== false) {
        $model = str_ireplace('YOUR_FOLDER_ID', $folderId, $model);
    }

    // Короткое имя вида qwen/... или qwen-model
    if (!str_starts_with($model, 'gpt://')) {
        return 'gpt://' . $folderId . '/' . ltrim($model, '/');
    }

    return $model;
}

/**
 * Запасные варианты модели, если указанная не найдена в каталоге.
 */
function fallback_models(string $folderId): array
{
    return [
        'gpt://' . $folderId . '/qwen4-35b-a3b/latest',
        'gpt://' . $folderId . '/qwen3.6-35b-a3b/latest',
    ];
}

/**
 * Одна попытка запроса. Не прерывает выполнение, возвращает результат.
 */
function try_model(string $transcript, string $model, array $yandex, array $generation): array
{
    $payload = [
        'model'       => $model,
        'temperature' => $generation['temperature'],
        'max_tokens'  => $generation['max_tokens'],
        'messages'    => [
            ['role' => 'system', 'content' => system_prompt()],
            ['role' => 'user',   'content' => user_prompt($transcript)],
        ],
    ];

    $ch = curl_init(rtrim($yandex['base_url'], '/') . '/chat/completions');

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $yandex['timeout'],
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Api-Key ' . $yandex['api_key'],
            'OpenAI-Project: ' . $yandex['folder_id'],
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    $raw    = curl_exec($ch);
    $errno  = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errStr = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => 502, 'error' => 'сеть: ' . ($errStr ?: 'код ' . $errno), 'data' => null];
    }

    $data = json_decode($raw, true);

    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'error' => extract_error($data), 'data' => null];
    }

    $content = $data['choices'][0]['message']['content'] ?? null;

    if (!is_string($content) || trim($content) === '') {
        return ['ok' => false, 'status' => $status, 'error' => 'пустой ответ модели', 'data' => null];
    }

    $parsed = parse_model_json($content);

    if ($parsed === null) {
        return ['ok' => false, 'status' => $status, 'error' => 'не удалось разобрать JSON', 'data' => null];
    }

    return ['ok' => true, 'status' => $status, 'error' => '', 'data' => $parsed];
}

/**
 * Запрос к модели и разбор ответа (с откатом на запасные модели).
 */
function request_summary(string $transcript, string $model, array $yandex, array $generation): array
{
    $payload = [
        'model'       => $model,
        'temperature' => $generation['temperature'],
        'max_tokens'  => $generation['max_tokens'],
        'messages'    => [
            ['role' => 'system', 'content' => system_prompt()],
            ['role' => 'user',   'content' => user_prompt($transcript)],
        ],
    ];

    $ch = curl_init(rtrim($yandex['base_url'], '/') . '/chat/completions');

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $yandex['timeout'],
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Api-Key ' . $yandex['api_key'],
            'OpenAI-Project: ' . $yandex['folder_id'],
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    $raw    = curl_exec($ch);
    $errno  = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errStr = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        fail('Сеть до Yandex AI Studio недоступна: ' . ($errStr ?: 'код ' . $errno), 502);
    }

    $data = json_decode($raw, true);

    if ($status === 401 || $status === 403) {
        fail('Yandex отклонил ключ или нет доступа к модели (' . $status . '): ' . extract_error($data), 502);
    }

    if ($status >= 400) {
        fail('Yandex вернул ошибку ' . $status . ': ' . extract_error($data), 502);
    }

    $content = $data['choices'][0]['message']['content'] ?? null;

    if (!is_string($content) || trim($content) === '') {
        fail('Модель вернула пустой ответ', 502);
    }

    $parsed = parse_model_json($content);

    if ($parsed === null) {
        fail('Не удалось разобрать ответ модели как JSON', 502);
    }

    return $parsed;
}

/**
 * Достать текст ошибки из ответа Yandex.
 */
function extract_error(mixed $data): string
{
    if (is_array($data)) {
        return (string) ($data['error']['message'] ?? $data['message'] ?? json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    return 'нет деталей';
}

/**
 * Разобрать JSON из ответа модели, пережив обёртки вида ```json ... ```.
 */
function parse_model_json(string $content): ?array
{
    $content = trim($content);
    $content = preg_replace('/^```(?:json)?\s*/i', '', $content) ?? $content;
    $content = preg_replace('/\s*```$/', '', $content) ?? $content;
    $content = trim($content);

    $data = json_decode($content, true);
    if (is_array($data)) {
        return $data;
    }

    // Вырезать первый сбалансированный блок объекта
    $start = strpos($content, '{');
    $end   = strrpos($content, '}');

    if ($start !== false && $end !== false && $end > $start) {
        $slice = substr($content, $start, $end - $start + 1);
        $data  = json_decode($slice, true);
        if (is_array($data)) {
            return $data;
        }
    }

    return null;
}

/**
 * Системный промпт: задаёт роль и контракт ответа.
 */
function system_prompt(): string
{
    return <<<'PROMPT'
Ты — аналитик деловых встреч. Тебе передают расшифровку разговора.

Проанализируй текст и верни СТРОГО один JSON-объект без пояснений и без текста вокруг, со схемой:

{
  "title": "Короткое название встречи, до 8 слов",
  "summary": "Резюме на 3-5 предложений: о чём договорились и к чему пришли",
  "decisions": ["Принятое решение — одним предложением"],
  "tasks": [
    {
      "title": "Что сделать, начиная с глагола",
      "owner": "Имя исполнителя или null, если не назван",
      "due": "Срок в формате YYYY-MM-DD или null, если не назван",
      "priority": "high | medium | low"
    }
  ]
}

Правила:
- Опирайся только на текст расшифровки. Ничего не выдумывай.
- Поле due заполняй ВСЕГДА, когда в тексте названа дата или срок, даже в разговорной
  форме («к 28 января», «до конца месяца», «на следующей неделе»). Переводи её в формат
  YYYY-MM-DD, беря ближайшую подходящую дату. Только если срок не упоминается вовсе — null.
- Не дублируй срок в заголовке задачи: поле title описывает только действие и результат.
- Если исполнитель или срок не названы явно — ставь null, а не догадывайся.
- Формулируй задачи как действие с результатом, а не как тему обсуждения.
- Ответ давай на языке расшифровки.
- В summary не перечисляй задачи — это отдельный список.
- Если задач нет, верни пустой массив tasks.
PROMPT;
}

/**
 * Пользовательский промпт с текстом встречи.
 */
function user_prompt(string $transcript): string
{
    return "Расшифровка встречи:\n\n<<<\n" . $transcript . "\n>>>";
}