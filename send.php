<?php
declare(strict_types=1);

/**
 * Обработчик заявок с сайта damirco.ru.
 * Требования: PHP 8+, включённая функция mail().
 * После переноса на REG.RU создайте ящик no-reply@damirco.ru
 * и настройте SPF/DKIM для домена.
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$TO   = 'damirgrupp@mail.ru';
$FROM = 'no-reply@damirco.ru';
$SITE = 'damirco.ru';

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

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
}

// Honeypot: боты заполняют скрытое поле.
if (field('_gotcha') !== '') {
    respond(200, ['ok' => true]);
}

$name    = field('Name', 100);
$email   = field('Email', 200);
$phone   = field('Phone', 40);
$comment = field('Comment', 4000);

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
    respond(500, ['ok' => false, 'error' => 'Не удалось отправить заявку. Позвоните нам или напишите на damirgrupp@mail.ru.']);
}

respond(200, ['ok' => true]);
