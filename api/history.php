<?php
/**
 * Эндпоинт истории встреч.
 *
 * GET    /api/history.php                 — список с фильтрами
 *          ?q=название&date_from=YYYY-MM-DD&date_to=YYYY-MM-DD&limit=50&offset=0
 * GET    /api/history.php?id=123          — одна встреча целиком
 * DELETE /api/history.php?id=123          — удалить встречу
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo    = db();

if ($method === 'DELETE') {
    delete_meeting($pdo);
    return;
}

if ($method !== 'GET') {
    header('Allow: GET, DELETE');
    fail('Метод не поддерживается', 405);
}

$idParam = $_GET['id'] ?? null;

if ($idParam !== null && $idParam !== '') {
    if (!is_string($idParam) || !preg_match('/^[1-9]\d*$/', $idParam)) {
        fail('Параметр id должен быть положительным целым числом', 400);
    }

    show_meeting($pdo, (int) $idParam);
    return;
}

list_meetings($pdo);

/**
 * Список встреч с фильтрами. Транскрипт в выдаче не нужен.
 */
function list_meetings(PDO $pdo): never
{
    $where  = [];
    $params = [];

    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        // Ищем и в названии, и в резюме; %, _ и \ экранируем, чтобы искать буквально
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where[]      = "(title LIKE :q ESCAPE '\\' OR summary LIKE :q ESCAPE '\\')";
        $params[':q'] = $like;
    }

    $from = trim((string) ($_GET['date_from'] ?? ''));
    if ($from !== '') {
        if (!is_valid_date($from)) {
            fail('Некорректная дата в параметре date_from, ожидается YYYY-MM-DD', 400);
        }
        $where[]            = 'date(created_at) >= :date_from';
        $params[':date_from'] = $from;
    }

    $to = trim((string) ($_GET['date_to'] ?? ''));
    if ($to !== '') {
        if (!is_valid_date($to)) {
            fail('Некорректная дата в параметре date_to, ожидается YYYY-MM-DD', 400);
        }
        $where[]         = 'date(created_at) <= :date_to';
        $params[':date_to'] = $to;
    }

    $sql = 'SELECT id, title, summary, tasks, model, created_at FROM meetings';

    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $total = count_meetings($pdo, $where, $params);

    $limit  = clamp_int($_GET['limit'] ?? 50, 1, 200);
    $offset = clamp_int($_GET['offset'] ?? 0, 0, PHP_INT_MAX);

    $sql .= ' ORDER BY datetime(created_at) DESC, id DESC LIMIT :limit OFFSET :offset';

    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll() as $row) {
        $items[] = map_meeting_row($row);
    }

    respond([
        'items'  => $items,
        'total'  => $total,
        'limit'  => $limit,
        'offset' => $offset,
    ]);
}

/**
 * Одна встреча целиком, вместе с транскриптом.
 */
function show_meeting(PDO $pdo, int $id): never
{
    $stmt = $pdo->prepare('SELECT * FROM meetings WHERE id = :id');
    $stmt->execute([':id' => $id]);

    $row = $stmt->fetch();

    if ($row === false) {
        fail('Встреча не найдена', 404);
    }

    respond([
        'id'         => (int) $row['id'],
        'title'      => (string) $row['title'],
        'transcript' => (string) $row['transcript'],
        'summary'    => (string) $row['summary'],
        'decisions'  => json_decode((string) $row['decisions'], true) ?: [],
        'tasks'      => json_decode((string) $row['tasks'], true) ?: [],
        'model'      => (string) $row['model'],
        'created_at' => (string) $row['created_at'],
    ]);
}

/**
 * Удаление встречи.
 */
function delete_meeting(PDO $pdo): never
{
    $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;

    if ($id <= 0) {
        $body = read_json_body();
        $id   = (int) ($body['id'] ?? 0);
    }

    if ($id <= 0) {
        fail('Не указан id встречи', 400);
    }

    $stmt = $pdo->prepare('DELETE FROM meetings WHERE id = :id');
    $stmt->execute([':id' => $id]);

    if ($stmt->rowCount() === 0) {
        fail('Встреча не найдена', 404);
    }

    respond(['deleted' => $id]);
}

/**
 * Сколько встреч подходит под фильтр.
 */
function count_meetings(PDO $pdo, array $where, array $params): int
{
    $sql = 'SELECT COUNT(*) FROM meetings';

    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (int) $stmt->fetchColumn();
}

/**
 * Привести строку БД к формату для клиента.
 */
function map_meeting_row(array $row): array
{
    return [
        'id'         => (int) $row['id'],
        'title'      => (string) $row['title'],
        'summary'    => mb_substr((string) $row['summary'], 0, 300),
        'task_count' => count(json_decode((string) $row['tasks'], true) ?: []),
        'model'      => (string) $row['model'],
        'created_at' => (string) $row['created_at'],
    ];
}

/**
 * Проверка строки вида YYYY-MM-DD.
 */
function is_valid_date(string $value): bool
{
    if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    [$y, $m, $d] = array_map('intval', explode('-', $value));

    return checkdate($m, $d, $y);
}

/**
 * Безопасное приведение к положительному целому с ограничением.
 */
function clamp_int(mixed $value, int $min, int $max): int
{
    $value = (int) $value;

    return max($min, min($max, $value));
}