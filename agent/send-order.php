<?php
declare(strict_types=1);

/**
 * Приём заявок и заказов со страницы агента /agent/.
 * Отправляет письмо на damirgrupp@mail.ru через локальный MTA хостинга.
 *
 * Хранилище логов и счётчиков — вне web-root:
 * /var/www/u3750364/data/damirco-mail/
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const TO_EMAIL   = 'damirgrupp@mail.ru';
const FROM_EMAIL = 'zakaz@damirco.ru';
const SITE       = 'damirco.ru';
const STORAGE    = '/var/www/u3750364/data/damirco-mail';

const MAX_PER_HOUR     = 10;
const MIN_INTERVAL_SEC = 20;

function respond(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function storage_dir(string $sub = ''): ?string
{
    $base = STORAGE;
    if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
        $base = rtrim(sys_get_temp_dir(), '/') . '/damirco-mail';
        if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
            return null;
        }
    }
    if ($sub !== '') {
        $dir = $base . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        return $dir;
    }
    return $base;
}

function log_line(string $message): void
{
    $dir = storage_dir('logs');
    if (!$dir) {
        return;
    }
    @file_put_contents(
        $dir . '/orders.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

/**
 * Локальный архив заявок: страховка на случай, если письмо не дойдёт
 * или попадёт в спам. Файл лежит вне web-root.
 */
function archive(array $record): void
{
    $dir = storage_dir('orders');
    if (!$dir) {
        return;
    }
    $file = $dir . '/' . date('Y-m') . '.jsonl';
    @file_put_contents(
        $file,
        json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function clean(string $value, int $max): string
{
    $value = str_replace(["\r", "\0"], '', $value);
    $value = trim($value);
    $len = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    if ($len > $max) {
        $value = function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }
    return $value;
}

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/**
 * Простое ограничение частоты по IP: не чаще одного раза в 20 секунд
 * и не больше 10 заявок в час.
 */
function rate_limit(string $ip): bool
{
    $dir = storage_dir('rate');
    if (!$dir) {
        return true;
    }
    $file = $dir . '/' . sha1($ip) . '.json';
    $now = time();

    $fp = @fopen($file, 'c+');
    if (!$fp) {
        return true;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return true;
    }

    $raw = stream_get_contents($fp);
    $data = json_decode($raw ?: '[]', true);
    if (!is_array($data)) {
        $data = [];
    }
    $last = (int)($data['last'] ?? 0);
    $stamps = array_values(array_filter(
        is_array($data['stamps'] ?? null) ? $data['stamps'] : [],
        static fn($t): bool => is_int($t) && $t > $now - 3600
    ));

    if ($last > 0 && ($now - $last) < MIN_INTERVAL_SEC) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }
    if (count($stamps) >= MAX_PER_HOUR) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }

    $stamps[] = $now;
    $data = ['last' => $now, 'stamps' => $stamps];
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
}

// Защита от отправки с чужих сайтов: если браузер сообщает Origin/Referer,
// он должен указывать на наш домен.
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
$referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
$sourceHost = '';
foreach ([$origin, $referer] as $url) {
    if ($url !== '') {
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $sourceHost = strtolower($host);
            break;
        }
    }
}
if ($sourceHost !== '' && !in_array($sourceHost, ['damirco.ru', 'www.damirco.ru'], true)) {
    respond(403, ['ok' => false, 'error' => 'Недопустимый источник запроса.']);
}

$contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($contentType, 'application/json')) {
    $raw = file_get_contents('php://input') ?: '';
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        respond(400, ['ok' => false, 'error' => 'Некорректные данные.']);
    }
} else {
    $payload = $_POST;
}

$field = static function (string $name, int $max, array $src): string {
    $value = $src[$name] ?? '';
    return is_string($value) ? clean($value, $max) : '';
};

// Honeypot: скрытое поле заполняют только боты. Отвечаем «успехом» молча.
if ($field('_gotcha', 200, $payload) !== '') {
    respond(200, ['ok' => true]);
}

$name    = $field('name', 100, $payload);
$phone   = $field('phone', 40, $payload);
$email   = $field('email', 200, $payload);
$comment = $field('comment', 4000, $payload);
$order   = $field('order', 8000, $payload);
$page    = $field('page', 300, $payload);

$errors = [];
if ($name === '') {
    $errors[] = 'Укажите имя.';
}
if ($phone === '' && $email === '') {
    $errors[] = 'Укажите телефон или email.';
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Проверьте email.';
}
if ($phone !== '' && preg_match('/[^0-9+()\-\s]/u', $phone)) {
    $errors[] = 'Проверьте номер телефона.';
}
if ($errors) {
    respond(422, ['ok' => false, 'error' => implode(' ', $errors)]);
}

$ip = client_ip();
if (!rate_limit($ip)) {
    log_line('rate-limited ip=' . $ip);
    respond(429, ['ok' => false, 'error' => 'Слишком часто. Подождите немного и попробуйте снова.']);
}

$hasOrder = $order !== '';
$positions = (int)($payload['positions'] ?? 0);
if ($hasOrder && $positions < 1) {
    $positions = 1;
}

$subject = $hasOrder
    ? 'Заказ с сайта ' . SITE . ' — ' . $positions . ' поз.'
    : 'Заявка с сайта ' . SITE;
if ($name !== '') {
    $subject .= ' — ' . $name;
}

$body = "Новая заявка со страницы агента https://" . SITE . "/agent/\n\n"
      . "Имя: {$name}\n"
      . 'Телефон: ' . ($phone !== '' ? $phone : 'не указан') . "\n"
      . 'Email: ' . ($email !== '' ? $email : 'не указан') . "\n\n";

if ($comment !== '') {
    $body .= "Комментарий:\n{$comment}\n\n";
}

// Если клиент оставил в комментарии тот же состав заказа — не дублируем его.
$commentHasOrder = !empty($payload['commentHasOrder']);
if ($hasOrder && !$commentHasOrder) {
    $body .= "Состав заказа:\n{$order}\n\n";
}

$body .= 'Дата: ' . date('d.m.Y H:i:s') . "\n"
       . 'IP: ' . $ip . "\n"
       . 'Страница: ' . ($page !== '' ? $page : '—') . "\n";

$replyTo = ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) ? $email : TO_EMAIL;

$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: DAMIR GROUPP <' . FROM_EMAIL . '>',
    'Reply-To: ' . $replyTo,
    'X-Mailer: PHP/' . phpversion(),
];

$encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
$sent = @mail(TO_EMAIL, $encodedSubject, $body, implode("\r\n", $headers), '-f' . FROM_EMAIL);

archive([
    'at' => date('c'),
    'ip' => $ip,
    'name' => $name,
    'phone' => $phone,
    'email' => $email,
    'comment' => $comment,
    'order' => $order,
    'positions' => $positions,
    'page' => $page,
    'mail' => $sent ? 'sent' : 'failed',
    'subject' => $subject,
]);

if (!$sent) {
    log_line('mail-failed ip=' . $ip . ' subject="' . $subject . '"');
    respond(500, [
        'ok' => false,
        'error' => 'Не удалось отправить письмо. Позвоните: 8 (495) 363-71-60 или напишите на damirgrupp@mail.ru.',
    ]);
}

log_line('sent ip=' . $ip . ' subject="' . $subject . '"');
respond(200, ['ok' => true]);
