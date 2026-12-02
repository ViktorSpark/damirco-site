<?php
declare(strict_types=1);

/**
 * Server-side storage for the Damir Group knowledge base editor.
 *
 * Data and backups live outside the public web root:
 *   /var/www/u3750364/data/damirco-kb/
 *
 * The public site reads `state`; writes require an authenticated session
 * with a CSRF token. Backups are created before every save/restore/delete.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$PRIVATE = dirname(__DIR__, 3) . '/damirco-kb';
$CONFIG_FILE = $PRIVATE . '/config.php';
if (!is_file($CONFIG_FILE)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Сервер не настроен.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/** @var array{password_hash:string,session_name:string,max_backups:int,max_edit_bytes:int} $CONFIG */
$CONFIG = require $CONFIG_FILE;
$EDITS = $PRIVATE . '/edits';
$BACKUPS = $PRIVATE . '/backups';
$LOGS = $PRIVATE . '/logs';
foreach ([$EDITS, $BACKUPS, $LOGS] as $dir) {
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Не удалось создать хранилище.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

function respond(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function valid_path(string $path): bool
{
    return (bool) preg_match(
        '#^/knowledge/(?:items/[a-z0-9-]+\.html|categories/[a-z0-9-]+\.html|gost-din-iso\.html|index\.html)?$#',
        $path
    );
}

function path_key(string $path): string
{
    return hash('sha256', $path);
}

function edit_file(string $path): string
{
    global $EDITS;
    return $EDITS . '/' . path_key($path) . '.json';
}

function read_edit(string $path): array
{
    $file = edit_file($path);
    if (!is_file($file)) {
        return ['saved' => null, 'updated_at' => null, 'revision' => 0];
    }
    $raw = file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return ['saved' => null, 'updated_at' => null, 'revision' => 0];
    }
    return [
        'saved' => $data['saved'] ?? null,
        'updated_at' => $data['updated_at'] ?? null,
        'revision' => (int) ($data['revision'] ?? 0),
    ];
}

function write_json_atomic(string $file, array $data): bool
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    $tmp = $file . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function audit(string $action, string $path, array $extra = []): void
{
    global $LOGS;
    $file = $LOGS . '/audit.log';
    if (is_file($file) && filesize($file) > 5 * 1024 * 1024) {
        @rename($file, $LOGS . '/audit-' . date('Ymd-His') . '.log');
    }
    $line = json_encode([
        'at' => gmdate('c'),
        'action' => $action,
        'path' => $path,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'ua' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300),
    ] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line !== false) {
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}

function start_session(array $config): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name((string) $config['session_name']);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/knowledge/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

function is_authenticated(): bool
{
    $at = (int) ($_SESSION['kb_auth_at'] ?? 0);
    return !empty($_SESSION['kb_auth']) && $at > 0 && (time() - $at) < 28800;
}

function require_auth(): void
{
    if (!is_authenticated()) {
        respond(401, ['ok' => false, 'error' => 'Требуется авторизация.']);
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['kb_csrf'])) {
        $_SESSION['kb_csrf'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['kb_csrf'];
}

function require_csrf(array $body): void
{
    $token = (string) ($body['csrf'] ?? '');
    if ($token === '' || !hash_equals(csrf_token(), $token)) {
        respond(403, ['ok' => false, 'error' => 'Неверный CSRF-токен. Обновите страницу.']);
    }
}

function normalize_saved(array $saved): array
{
    $allowed = ['title', 'desc', 'sources', 'table', 'photos'];
    $clean = [];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $saved)) {
            $clean[$key] = $saved[$key];
        }
    }
    return $clean;
}

function create_backup(string $path, array $payload): void
{
    global $BACKUPS, $CONFIG;
    $key = path_key($path);
    $dir = $BACKUPS . '/' . $key;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return;
    }
    $revision = (int) ($payload['revision'] ?? 0);
    $name = date('Ymd-His') . '-r' . $revision . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.json';
    write_json_atomic($dir . '/' . $name, $payload);

    $files = glob($dir . '/*.json') ?: [];
    usort($files, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));
    $limit = max(5, (int) ($CONFIG['max_backups'] ?? 50));
    foreach (array_slice($files, $limit) as $old) {
        @unlink($old);
    }
}

function list_backups(string $path): array
{
    global $BACKUPS;
    $dir = $BACKUPS . '/' . path_key($path);
    $out = [];
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $out[] = [
            'name' => basename($file),
            'size' => filesize($file) ?: 0,
            'created_at' => gmdate('c', filemtime($file) ?: time()),
        ];
    }
    usort($out, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
    return $out;
}

function login_attempts_file(): string
{
    global $LOGS;
    return $LOGS . '/login-attempts.json';
}

function check_login_rate_limit(): void
{
    $file = login_attempts_file();
    $now = time();
    $attempts = [];
    if (is_file($file)) {
        $raw = file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data)) {
            foreach ($data as $ts) {
                if (is_int($ts) && $now - $ts < 600) {
                    $attempts[] = $ts;
                }
            }
        }
    }
    if (count($attempts) >= 8) {
        respond(429, ['ok' => false, 'error' => 'Слишком много попыток. Повторите через 10 минут.']);
    }
}

function record_failed_login(): void
{
    $file = login_attempts_file();
    $now = time();
    $attempts = [];
    if (is_file($file)) {
        $raw = file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data)) {
            foreach ($data as $ts) {
                if (is_int($ts) && $now - $ts < 600) {
                    $attempts[] = $ts;
                }
            }
        }
    }
    $attempts[] = $now;
    @file_put_contents($file, json_encode($attempts), LOCK_EX);
}

function clear_login_attempts(): void
{
    @unlink(login_attempts_file());
}

$action = (string) ($_GET['action'] ?? '');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($action === 'state') {
    if ($method !== 'GET') {
        respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
    }
    $path = (string) ($_GET['path'] ?? '');
    if (!valid_path($path)) {
        respond(400, ['ok' => false, 'error' => 'Некорректный путь страницы.']);
    }
    $edit = read_edit($path);
    respond(200, ['ok' => true, 'path' => $path] + $edit);
}

if ($action === 'login') {
    if ($method !== 'POST') {
        respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
    }
    check_login_rate_limit();
    $body = request_json();
    $password = (string) ($body['password'] ?? '');
    if ($password === '' || !password_verify($password, (string) $CONFIG['password_hash'])) {
        record_failed_login();
        audit('login_failed', '', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '']);
        respond(401, ['ok' => false, 'error' => 'Неверный пароль.']);
    }
    clear_login_attempts();
    start_session($CONFIG);
    session_regenerate_id(true);
    $_SESSION['kb_auth'] = true;
    $_SESSION['kb_auth_at'] = time();
    $_SESSION['kb_csrf'] = bin2hex(random_bytes(32));
    audit('login', '');
    respond(200, ['ok' => true, 'csrf' => csrf_token()]);
}

if ($action === 'me') {
    start_session($CONFIG);
    respond(200, [
        'ok' => true,
        'authenticated' => is_authenticated(),
        'csrf' => is_authenticated() ? csrf_token() : null,
    ]);
}

if ($action === 'logout') {
    start_session($CONFIG);
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
    respond(200, ['ok' => true]);
}

if ($action === 'save') {
    if ($method !== 'POST') {
        respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
    }
    start_session($CONFIG);
    require_auth();
    $body = request_json();
    require_csrf($body);
    $path = (string) ($body['path'] ?? '');
    $saved = $body['saved'] ?? null;
    if (!valid_path($path) || !is_array($saved)) {
        respond(400, ['ok' => false, 'error' => 'Некорректные данные.']);
    }
    $clean = normalize_saved($saved);
    $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        respond(400, ['ok' => false, 'error' => 'Не удалось сериализовать данные.']);
    }
    if (strlen($encoded) > (int) $CONFIG['max_edit_bytes']) {
        respond(413, ['ok' => false, 'error' => 'Слишком большой объём изменений.']);
    }

    $current = read_edit($path);
    if (is_array($current['saved'])) {
        create_backup($path, [
            'path' => $path,
            'saved' => $current['saved'],
            'updated_at' => $current['updated_at'],
            'revision' => $current['revision'],
        ]);
    }

    $revision = (int) $current['revision'] + 1;
    $payload = [
        'path' => $path,
        'saved' => $clean,
        'updated_at' => gmdate('c'),
        'revision' => $revision,
    ];
    if (!write_json_atomic(edit_file($path), $payload)) {
        respond(500, ['ok' => false, 'error' => 'Не удалось сохранить изменения.']);
    }
    audit('save', $path, ['revision' => $revision]);
    respond(200, ['ok' => true, 'updated_at' => $payload['updated_at'], 'revision' => $revision]);
}

if ($action === 'delete') {
    if ($method !== 'POST') {
        respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
    }
    start_session($CONFIG);
    require_auth();
    $body = request_json();
    require_csrf($body);
    $path = (string) ($body['path'] ?? '');
    if (!valid_path($path)) {
        respond(400, ['ok' => false, 'error' => 'Некорректный путь.']);
    }
    $current = read_edit($path);
    if (is_array($current['saved'])) {
        create_backup($path, [
            'path' => $path,
            'saved' => $current['saved'],
            'updated_at' => $current['updated_at'],
            'revision' => $current['revision'],
        ]);
    }
    @unlink(edit_file($path));
    audit('delete', $path);
    respond(200, ['ok' => true]);
}

if ($action === 'backups') {
    start_session($CONFIG);
    require_auth();
    $path = (string) ($_GET['path'] ?? '');
    if (!valid_path($path)) {
        respond(400, ['ok' => false, 'error' => 'Некорректный путь.']);
    }
    respond(200, ['ok' => true, 'backups' => list_backups($path)]);
}

if ($action === 'restore') {
    if ($method !== 'POST') {
        respond(405, ['ok' => false, 'error' => 'Метод не поддерживается.']);
    }
    start_session($CONFIG);
    require_auth();
    $body = request_json();
    require_csrf($body);
    $path = (string) ($body['path'] ?? '');
    $name = (string) ($body['backup'] ?? '');
    if (!valid_path($path) || !preg_match('/^[0-9]{8}-[0-9]{6}-r[0-9]+-[a-f0-9]{6}\.json$/', $name)) {
        respond(400, ['ok' => false, 'error' => 'Некорректная резервная копия.']);
    }
    global $BACKUPS;
    $file = $BACKUPS . '/' . path_key($path) . '/' . $name;
    if (!is_file($file)) {
        respond(404, ['ok' => false, 'error' => 'Резервная копия не найдена.']);
    }
    $raw = file_get_contents($file);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || !is_array($data['saved'] ?? null)) {
        respond(422, ['ok' => false, 'error' => 'Повреждённая резервная копия.']);
    }
    $current = read_edit($path);
    if (is_array($current['saved'])) {
        create_backup($path, [
            'path' => $path,
            'saved' => $current['saved'],
            'updated_at' => $current['updated_at'],
            'revision' => $current['revision'],
        ]);
    }
    $revision = (int) $current['revision'] + 1;
    $payload = [
        'path' => $path,
        'saved' => normalize_saved($data['saved']),
        'updated_at' => gmdate('c'),
        'revision' => $revision,
    ];
    if (!write_json_atomic(edit_file($path), $payload)) {
        respond(500, ['ok' => false, 'error' => 'Не удалось восстановить.']);
    }
    audit('restore', $path, ['revision' => $revision, 'backup' => $name]);
    respond(200, ['ok' => true, 'revision' => $revision]);
}

respond(404, ['ok' => false, 'error' => 'Неизвестное действие.']);
