<?php
declare(strict_types=1);

/**
 * Приём ответов на квиз /quiz/.
 * Отправляет письмо на damirgrupp@mail.ru через локальный MTA хостинга.
 * Логи и архив — вне web-root: /var/www/u3750364/data/damirco-mail/quiz/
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
    $base = STORAGE . '/quiz';
    if (!is_dir($base) && !@mkdir($base, 0700, true) && !is_dir($base)) {
        $base = rtrim(sys_get_temp_dir(), '/') . '/damirco-mail/quiz';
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
        @file_put_contents(
            $dir . '/quiz.log',
            '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }
}

function archive(array $record): void
{
    $dir = storage_dir('responses');
    if (!$dir) {
        return;
    }
    @file_put_contents(
        $dir . '/' . date('Y-m') . '.jsonl',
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

// Защита от отправки с чужих сайтов.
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

// Honeypot: скрытое поле заполняют только боты.
if ($field('_gotcha', 200, $payload) !== '') {
    respond(200, ['ok' => true]);
}

$email        = $field('contact_email', 200, $payload);
$name         = $field('contact_name', 100, $payload);
$company      = $field('contact_company', 200, $payload);
$channel      = $field('contact_channel', 100, $payload);
$channelExtra = $field('contact_channel_custom', 200, $payload);

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(422, ['ok' => false, 'error' => 'Укажите корректный e-mail.']);
}
if ($name === '') {
    respond(422, ['ok' => false, 'error' => 'Укажите имя.']);
}
if ($company === '') {
    respond(422, ['ok' => false, 'error' => 'Укажите наименование компании.']);
}

$ip = client_ip();
if (!rate_limit($ip)) {
    log_line('rate-limited ip=' . $ip);
    respond(429, ['ok' => false, 'error' => 'Слишком часто. Подождите немного и попробуйте снова.']);
}

$rawAnswers = $payload['answers'] ?? [];
if (!is_array($rawAnswers)) {
    $rawAnswers = [];
}
if (count($rawAnswers) > 30) {
    $rawAnswers = array_slice($rawAnswers, 0, 30);
}

$answers = [];
foreach ($rawAnswers as $a) {
    if (!is_array($a)) {
        continue;
    }
    $answers[] = [
        'sec'    => clean(is_string($a['sec'] ?? null) ? $a['sec'] : '', 200),
        'n'      => clean(is_string($a['n'] ?? null) ? $a['n'] : '', 10),
        'q'      => clean(is_string($a['q'] ?? null) ? $a['q'] : '', 500),
        'a'      => clean(is_string($a['a'] ?? null) ? $a['a'] : '', 2000),
        'custom' => clean(is_string($a['custom'] ?? null) ? $a['custom'] : '', 1000),
    ];
}

// Текст письма.
$answered = 0;
$unanswered = [];
$lines = [];
$lastSec = null;
foreach ($answers as $a) {
    if ($a['a'] === '' && $a['custom'] === '') {
        if ($a['n'] !== '') {
            $unanswered[] = $a['n'];
        }
    } else {
        $answered++;
    }
    if ($a['sec'] !== '' && $a['sec'] !== $lastSec) {
        $lines[] = '';
        $lines[] = '=== ' . $a['sec'] . ' ===';
        $lastSec = $a['sec'];
    }
    $lines[] = $a['n'] . '. ' . $a['q'];
    if ($a['a'] !== '') {
        $lines[] = 'Ответ: ' . $a['a'];
    }
    if ($a['custom'] !== '') {
        $lines[] = 'Свой вариант / комментарий: ' . $a['custom'];
    }
    if ($a['a'] === '' && $a['custom'] === '') {
        $lines[] = 'Ответ: — (нет ответа)';
    }
    $lines[] = '';
}

$channelText = $channel !== '' ? $channel : 'не указан';
if ($channelExtra !== '') {
    $channelText .= ($channel !== '' ? '; свой вариант: ' : '') . $channelExtra;
}

$subject = 'Квиз ' . SITE . ': ответы — ' . $name . ($company !== '' ? ', ' . $company : '') . ' (' . $answered . ' отв.)';

$body = "Ответы на квиз «15 вопросов, которые помогут нам стать лучше для вас»\n"
      . "https://" . SITE . "/quiz/\n\n"
      . "КОНТАКТЫ\n"
      . "E-mail: {$email}\n"
      . "Имя: {$name}\n"
      . "Компания: {$company}\n"
      . "Удобный способ связи: {$channelText}\n\n"
      . "ОТВЕТЫ (" . $answered . " из " . count($answers) . ")\n"
      . implode("\n", $lines)
      . ($unanswered ? "\nБез ответа: " . implode(', ', $unanswered) . "\n" : '')
      . "\nДата: " . date('d.m.Y H:i:s') . "\n"
      . 'IP: ' . $ip . "\n"
      . 'Страница: ' . (string)($_SERVER['HTTP_REFERER'] ?? '—') . "\n";

$headers = [
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: DAMIR GROUPP <' . FROM_EMAIL . '>',
    'Reply-To: ' . $email,
    'X-Mailer: PHP/' . phpversion(),
];

$encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
$sent = @mail(TO_EMAIL, $encodedSubject, $body, implode("\r\n", $headers), '-f' . FROM_EMAIL);

archive([
    'at' => date('c'),
    'ip' => $ip,
    'email' => $email,
    'name' => $name,
    'company' => $company,
    'channel' => $channel,
    'channel_custom' => $channelExtra,
    'answered' => $answered,
    'answers' => $answers,
    'mail' => $sent ? 'sent' : 'failed',
    'subject' => $subject,
]);

if (!$sent) {
    log_line('mail-failed ip=' . $ip . ' email=' . $email);
    respond(500, [
        'ok' => false,
        'error' => 'Не удалось отправить ответы. Попробуйте ещё раз или напишите нам на damirgrupp@mail.ru.',
    ]);
}

log_line('sent ip=' . $ip . ' email=' . $email . ' answered=' . $answered);
respond(200, ['ok' => true]);
