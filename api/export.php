<?php
/**
 * Экспорт встречи в файл.
 *
 * GET /api/export.php?id=123&format=md
 * GET /api/export.php?id=123&format=csv
 *
 * Без id отдаёт ошибку. Формат по умолчанию — md.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// До отправки файла снимем JSON-заголовок из bootstrap
header_remove('Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    fail('Метод не поддерживается', 405);
}

$id     = (int) ($_GET['id'] ?? 0);
$format = strtolower(trim((string) ($_GET['format'] ?? 'md')));

if ($id <= 0) {
    fail('Не указан id встречи', 400);
}

if (!in_array($format, ['md', 'csv'], true)) {
    fail('Поддерживаются только форматы md и csv', 400);
}

$stmt = db()->prepare('SELECT * FROM meetings WHERE id = :id');
$stmt->execute([':id' => $id]);

$meeting = $stmt->fetch();

if ($meeting === false) {
    fail('Встреча не найдена', 404);
}

$meeting['decisions'] = json_decode((string) $meeting['decisions'], true) ?: [];
$meeting['tasks']     = json_decode((string) $meeting['tasks'], true) ?: [];

if ($format === 'csv') {
    export_csv($meeting);
} else {
    export_markdown($meeting);
}

/**
 * Markdown: резюме, решения, задачи, при необходимости транскрипт.
 */
function export_markdown(array $m): never
{
    $includeTranscript = ($_GET['transcript'] ?? '') === '1';

    $lines = [];
    $lines[] = '# ' . $m['title'];
    $lines[] = '';
    $lines[] = '*Встреча от ' . format_date($m['created_at']) . '*';
    $lines[] = '';

    $lines[] = '## Резюме';
    $lines[] = '';
    $lines[] = (string) $m['summary'] !== '' ? (string) $m['summary'] : '_Резюме не сформировано_';
    $lines[] = '';

    $lines[] = '## Решения';
    $lines[] = '';

    if ($m['decisions'] === []) {
        $lines[] = '_Решения не зафиксированы_';
    } else {
        foreach ($m['decisions'] as $i => $decision) {
            $lines[] = ($i + 1) . '. ' . (string) $decision;
        }
    }
    $lines[] = '';

    $lines[] = '## Задачи';
    $lines[] = '';

    if ($m['tasks'] === []) {
        $lines[] = '_Задачи не выявлены_';
    } else {
        $lines[] = '| Задача | Исполнитель | Срок | Приоритет |';
        $lines[] = '| --- | --- | --- | --- |';

        foreach ($m['tasks'] as $task) {
            $lines[] = '| ' . md_cell((string) ($task['title'] ?? ''))
                . ' | ' . md_cell(nullable_text($task['owner'] ?? null))
                . ' | ' . md_cell(nullable_text($task['due'] ?? null))
                . ' | ' . md_cell(priority_label($task['priority'] ?? null))
                . ' |';
        }
    }

    $lines[] = '';

    if ($includeTranscript && trim((string) $m['transcript']) !== '') {
        $lines[] = '## Расшифровка';
        $lines[] = '';
        $lines[] = '```';
        $lines[] = (string) $m['transcript'];
        $lines[] = '```';
        $lines[] = '';
    }

    send_file(
        implode("\n", $lines) . "\n",
        'meeting-' . (int) $m['id'] . '.md',
        'text/markdown; charset=utf-8'
    );
}

/**
 * CSV: одна строка на задачу. UTF-8 с BOM, чтобы Excel не ломал кириллицу.
 */
function export_csv(array $m): never
{
    $handle = fopen('php://temp', 'rwb');

    if ($handle === false) {
        fail('Не удалось сформировать файл', 500);
    }

    // BOM для корректного открытия в Excel
    fwrite($handle, "\xEF\xBB\xBF");

    fputcsv($handle, [
        'Встреча',
        'Дата',
        'Задача',
        'Исполнитель',
        'Срок',
        'Приоритет',
        'Резюме',
    ], ';');

    $tasks = $m['tasks'];

    if ($tasks === []) {
        fputcsv($handle, [
            $m['title'],
            format_date($m['created_at']),
            '',
            '',
            '',
            '',
            (string) $m['summary'],
        ], ';');
    } else {
        foreach ($tasks as $task) {
            fputcsv($handle, [
                $m['title'],
                format_date($m['created_at']),
                (string) ($task['title'] ?? ''),
                nullable_text($task['owner'] ?? null),
                nullable_text($task['due'] ?? null),
                priority_label($task['priority'] ?? null),
                (string) $m['summary'],
            ], ';');
        }
    }

    rewind($handle);
    $body = stream_get_contents($handle);
    fclose($handle);

    send_file(
        (string) $body,
        'meeting-' . (int) $m['id'] . '.csv',
        'text/csv; charset=utf-8'
    );
}

/**
 * Отдать строку как файл.
 */
function send_file(string $body, string $filename, string $contentType): never
{
    header('Content-Type: ' . $contentType);
    header('Content-Length: ' . strlen($body));
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    echo $body;
    exit;
}

/**
 * Значение для таблицы, если оно отсутствует.
 */
function nullable_text(mixed $value): string
{
    $value = trim((string) $value);

    return $value === '' || strtolower($value) === 'null' ? '—' : $value;
}

/**
 * Человекочитаемый приоритет.
 */
function priority_label(mixed $value): string
{
    return match (strtolower(trim((string) $value))) {
        'high'   => 'Высокий',
        'medium' => 'Средний',
        'low'    => 'Низкий',
        default  => '—',
    };
}

/**
 * Экранирование палок в ячейке Markdown-таблицы.
 */
function md_cell(string $value): string
{
    return str_replace(['|', "\n"], ['\\|', ' '], trim($value));
}

/**
 * Дата из БД в вид Д.ММ.ГГГГ.
 */
function format_date(string $createdAt): string
{
    $timestamp = strtotime($createdAt);

    return $timestamp === false ? $createdAt : date('d.m.Y H:i', $timestamp);
}