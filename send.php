<?php
declare(strict_types=1);

/**
 * Обработчик заявок с сайта damirco.ru.
 * Требования: PHP 8+, включённая функция mail().
 * Отправитель — существующий ящик zakaz@damirco.ru.
 * Для домена настроены MX, SPF и DKIM.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$TO   = 'damirgrupp@mail.ru';
$FROM = 'zakaz@damirco.ru';
$SITE = 'damirco.ru';
$STORAGE = '/var/www/u3750364/data/damirco-mail';

const MAX_PER_HOUR = 10;
const MIN_INTERVAL_SEC = 20;

function respond(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function field(string $name, int $max = 500): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value)) {
        return '';
    }
    $value = trim(str_replace(["\r", "\0"], '', $value));
    $len = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    if ($len > $max) {
        $value = function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }
    return $value;
}

/**
 * Каталог для логов и счётчиков вне web-root.
 */
function storage_dir(string $sub = ''): ?string
{
    global $STORAGE;
    $base = $STORAGE;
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
    if ($dir) {
        @file_put_contents($dir . '/leads.log', '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}

/**
 * Ограничение частоты по IP: не чаще раза в 20 секунд и не более 10 в час.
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
    if (($last > 0 && ($now - $last) < MIN_INTERVAL_SEC) || count($stamps) >= MAX_PER_HOUR) {
        flock($fp, LOCK_UN);
        fclose($fp);
        return false;
    }
    $stamps[] = $now;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode(['last' => $now, 'stamps' => $stamps]));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
}

// Если браузер сообщает источник, он должен быть нашим доменом.
$sourceHost = '';
foreach ([($_SERVER['HTTP_ORIGIN'] ?? ''), ($_SERVER['HTTP_REFERER'] ?? '')] as $url) {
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

$clientIp = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
if (!rate_limit($clientIp)) {
    log_line('rate-limited ip=' . $clientIp);
    respond(429, ['ok' => false, 'error' => 'Слишком часто. Попробуйте через минуту.']);
}

// Honeypot: боты заполняют скрытое поле.
if (field('_gotcha') !== '') {
    respond(200, ['ok' => true]);
}

$name    = field('Name', 100);
$email   = field('Email', 200);
$phone   = field('Phone', 40);
$comment = field('Comment', 12000);

$errors = [];
if ($name === '') {
    $errors[] = 'Укажите имя.';
}
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Укажите корректный email.';
}
if ($phone !== '' && preg_match('/[^0-9+()\-\s]/u', $phone)) {
    $errors[] = 'Проверьте номер телефона.';
}
if ($comment === '') {
    $comment = 'Не указан';
}

if ($errors) {
    respond(422, ['ok' => false, 'error' => implode(' ', $errors)]);
}

// Простое ограничение частоты: не чаще одной заявки в 10 секунд с сессии.
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}
$now = time();
if (!empty($_SESSION['last_lead_at']) && ($now - (int)$_SESSION['last_lead_at']) < 10) {
    respond(429, ['ok' => false, 'error' => 'Слишком часто. Попробуйте через 10 секунд.']);
}
$_SESSION['last_lead_at'] = $now;

$subject = 'Заявка с сайта ' . $SITE;
$body = "Новая заявка с сайта {$SITE}\n\n"
      . "Имя: {$name}\n"
      . "Email: {$email}\n"
      . "Телефон: " . ($phone !== '' ? $phone : 'не указан') . "\n"
      . "Комментарий:\n{$comment}\n\n"
      . 'Дата: ' . date('d.m.Y H:i:s') . "\n"
      . 'IP: ' . ($_SERVER['REMOTE_ADDR'] ?? 'неизвестен') . "\n"
      . 'Страница: ' . ($_SERVER['HTTP_REFERER'] ?? 'неизвестна') . "\n";

$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: DAMIR GROUPP <' . $FROM . '>',
    'Reply-To: ' . $email,
    'X-Mailer: PHP/' . phpversion(),
];

$encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
$sent = @mail($TO, $encodedSubject, $body, implode("\r\n", $headers), '-f' . $FROM);

if (!$sent) {
    error_log('Lead form mail() failed for ' . $SITE);
    log_line('mail-failed ip=' . $clientIp . ' email=' . $email);
    respond(500, ['ok' => false, 'error' => 'Не удалось отправить заявку. Позвоните нам или напишите на damirgrupp@mail.ru.']);
}

log_line('sent ip=' . $clientIp . ' email=' . $email);
respond(200, ['ok' => true]);
