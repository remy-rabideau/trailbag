<?php
/**
 * TrailBag accounts API.
 *
 * A tiny username/password backend for trailbag.html. Stores users, login
 * sessions and each user's recipe data in a single SQLite file.
 *
 * Endpoints (all JSON, all via api.php?action=...):
 *   GET  me        -> { user: {username} | null }
 *   POST register  { username, password } -> { user }
 *   POST login     { username, password } -> { user }
 *   POST logout
 *   GET  data      -> { data: {ingredients, recipes, rev, history} | null }
 *   POST data      { ingredients, recipes, rev, baseRevs }
 *                  -> 409 { data } if the stored rev isn't one of baseRevs
 *   POST password  { current, next }
 */

// ---------------------------------------------------------------------------
// Config
// ---------------------------------------------------------------------------

// Where the SQLite database lives. The data/ folder ships with an .htaccess
// that blocks web access. For extra safety you can point this at a folder
// outside public_html, e.g. '/home/YOURUSER/trailbag-data/trailbag.sqlite'.
const DB_PATH = __DIR__ . '/data/trailbag.sqlite';

// Set to false to stop new people from signing up (existing users can still log in).
const ALLOW_REGISTRATION = true;

const SESSION_COOKIE   = 'trailbag_session';
const SESSION_DAYS     = 30;
const MAX_DATA_BYTES   = 2 * 1024 * 1024; // 2 MB of recipes per user
const MAX_REV_HISTORY  = 200;             // recent save ids remembered per user
const LOGIN_MAX_FAILS  = 10;             // per IP...
const LOGIN_WINDOW_MIN = 15;              // ...per this many minutes

// ---------------------------------------------------------------------------

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

set_exception_handler(function ($e) {
    error_log('TrailBag API error: ' . $e->getMessage());
    respond(500, ['error' => 'Server error. Please try again.']);
});

function respond(int $status, array $body): void {
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;

    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        respond(500, ['error' => 'The pdo_sqlite PHP extension is not enabled on this server.']);
    }
    $dir = dirname(DB_PATH);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        respond(500, ['error' => 'Could not create the data folder. Check folder permissions.']);
    }

    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS users (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            username      TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            created_at    INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS sessions (
            token_hash TEXT PRIMARY KEY,
            user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            expires_at INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS user_data (
            user_id    INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
            data       TEXT NOT NULL,
            updated_at INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS login_failures (
            ip         TEXT NOT NULL,
            created_at INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_login_failures ON login_failures(ip, created_at);
    ');
    return $pdo;
}

function body(): array {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > MAX_DATA_BYTES + 1024) respond(413, ['error' => 'Too much data.']);
    $json = json_decode($raw, true);
    return is_array($json) ? $json : [];
}

function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
}

function cookie_path(): string {
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $dir === '' ? '/' : $dir . '/';
}

function set_session_cookie(string $value, int $expires): void {
    setcookie(SESSION_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => cookie_path(),
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function start_session(int $userId): void {
    $token   = bin2hex(random_bytes(32));
    $expires = time() + SESSION_DAYS * 86400;
    db()->prepare('INSERT INTO sessions (token_hash, user_id, expires_at) VALUES (?, ?, ?)')
        ->execute([hash('sha256', $token), $userId, $expires]);
    set_session_cookie($token, $expires);
}

function current_user(): ?array {
    $token = $_COOKIE[SESSION_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $hash = hash('sha256', $token);
    $stmt = db()->prepare('
        SELECT u.id, u.username, s.expires_at FROM sessions s JOIN users u ON u.id = s.user_id
        WHERE s.token_hash = ? AND s.expires_at > ?');
    $stmt->execute([$hash, time()]);
    $user = $stmt->fetch();
    if (!$user) return null;

    // Sliding expiry: anyone who uses the app at least once a month stays signed in.
    if ((int)$user['expires_at'] - time() < SESSION_DAYS * 86400 / 2) {
        $expires = time() + SESSION_DAYS * 86400;
        db()->prepare('UPDATE sessions SET expires_at = ? WHERE token_hash = ?')->execute([$expires, $hash]);
        set_session_cookie($token, $expires);
    }
    return $user;
}

function require_user(): array {
    $user = current_user();
    if (!$user) respond(401, ['error' => 'Please sign in.']);
    // All tabs share one sign-in. If another tab switched accounts, a tab still showing
    // the old account must not read or save as the new one.
    $expected = $_SERVER['HTTP_X_TRAILBAG_USER'] ?? null;
    if ($expected !== null && strcasecmp($expected, $user['username']) !== 0) {
        respond(401, ['error' => 'A different account is signed in now.']);
    }
    return $user;
}

function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function too_many_failures(): bool {
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_failures WHERE ip = ? AND created_at > ?');
    $stmt->execute([client_ip(), time() - LOGIN_WINDOW_MIN * 60]);
    return (int)$stmt->fetchColumn() >= LOGIN_MAX_FAILS;
}

function record_failure(): void {
    db()->prepare('INSERT INTO login_failures (ip, created_at) VALUES (?, ?)')->execute([client_ip(), time()]);
}

function validate_credentials(array $b): array {
    $username = trim((string)($b['username'] ?? ''));
    $password = (string)($b['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
        respond(400, ['error' => 'Username must be 3–32 characters: letters, numbers, _ . -']);
    }
    if (strlen($password) < 8)   respond(400, ['error' => 'Password must be at least 8 characters.']);
    if (strlen($password) > 200) respond(400, ['error' => 'Password is too long.']);
    return [$username, $password];
}

function cleanup(): void {
    // Cheap housekeeping on ~2% of requests.
    if (random_int(1, 50) !== 1) return;
    db()->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([time()]);
    db()->prepare('DELETE FROM login_failures WHERE created_at < ?')->execute([time() - 86400]);
}

// ---------------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------------

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_GET['action'] ?? '';

// Basic CSRF defence: every state-changing request must come from our own
// JavaScript (a custom header can't be sent by a plain cross-site form).
if ($method === 'POST' && ($_SERVER['HTTP_X_TRAILBAG'] ?? '') !== '1') {
    respond(403, ['error' => 'Bad request.']);
}

cleanup();

switch ("$method $action") {

    case 'GET me':
        $user = current_user();
        respond(200, [
            'user' => $user ? ['username' => $user['username']] : null,
            'registrationOpen' => ALLOW_REGISTRATION,
        ]);

    case 'POST register':
        if (!ALLOW_REGISTRATION) respond(403, ['error' => 'Sign-ups are closed.']);
        if (too_many_failures()) respond(429, ['error' => 'Too many attempts. Try again in a few minutes.']);
        [$username, $password] = validate_credentials(body());
        $exists = db()->prepare('SELECT 1 FROM users WHERE username = ?');
        $exists->execute([$username]);
        if ($exists->fetch()) {
            record_failure(); // slows down username enumeration
            respond(409, ['error' => 'That username is taken.']);
        }
        db()->prepare('INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)')
            ->execute([$username, password_hash($password, PASSWORD_DEFAULT), time()]);
        start_session((int)db()->lastInsertId());
        respond(200, ['user' => ['username' => $username]]);

    case 'POST login':
        if (too_many_failures()) respond(429, ['error' => 'Too many attempts. Try again in a few minutes.']);
        $b = body();
        $username = trim((string)($b['username'] ?? ''));
        $password = (string)($b['password'] ?? '');
        $stmt = db()->prepare('SELECT id, username, password_hash FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();
        if (!$user || !password_verify($password, $user['password_hash'])) {
            record_failure();
            respond(401, ['error' => 'Wrong username or password.']);
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        start_session((int)$user['id']);
        respond(200, ['user' => ['username' => $user['username']]]);

    case 'POST logout':
        $token = $_COOKIE[SESSION_COOKIE] ?? '';
        if (is_string($token) && $token !== '') {
            db()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        }
        set_session_cookie('', time() - 3600);
        respond(200, ['ok' => true]);

    case 'GET data':
        $user = require_user();
        $stmt = db()->prepare('SELECT data FROM user_data WHERE user_id = ?');
        $stmt->execute([$user['id']]);
        $row = $stmt->fetch();
        respond(200, ['data' => $row ? json_decode($row['data'], true) : null]);

    case 'POST data':
        $user = require_user();
        $b = body();
        if (!isset($b['ingredients'], $b['recipes']) || !is_array($b['ingredients']) || !is_array($b['recipes'])) {
            respond(400, ['error' => 'Invalid data.']);
        }
        // "rev" is a random id the app attaches to each save, used to recover unsaved changes safely.
        $rev = (isset($b['rev']) && is_string($b['rev']) && strlen($b['rev']) <= 64) ? $b['rev'] : null;
        // "baseRevs" lists the versions this save was built on. If something else has been
        // saved since (another tab or device), nothing is overwritten: the app gets the
        // newer data back, merges its changes into it and tries again.
        // Pages loaded before this check existed don't send it, and save as they always did.
        $baseRevs = (isset($b['baseRevs']) && is_array($b['baseRevs'])) ? $b['baseRevs'] : null;

        // Takes the write lock up front, so no other save can land between the check and the write.
        db()->exec('BEGIN IMMEDIATE');
        $stmt = db()->prepare('SELECT data FROM user_data WHERE user_id = ?');
        $stmt->execute([$user['id']]);
        $stored = $stmt->fetchColumn();
        $stmt->closeCursor();
        $current = is_string($stored) ? json_decode($stored, true) : null;
        if (is_array($current) && $baseRevs !== null && !in_array($current['rev'] ?? null, $baseRevs, true)) {
            db()->exec('ROLLBACK');
            respond(409, ['error' => 'Your data was changed somewhere else.', 'data' => $current]);
        }
        // Recent revs, so the app can tell whether a save it never got an answer for went through.
        $history = is_array($current['history'] ?? null) ? $current['history'] : [];
        if ($rev !== null && !in_array($rev, $history, true)) $history[] = $rev;
        $history = array_slice($history, -MAX_REV_HISTORY);

        $json = json_encode(['ingredients' => $b['ingredients'], 'recipes' => $b['recipes'], 'rev' => $rev, 'history' => $history]);
        if (strlen($json) > MAX_DATA_BYTES) {
            db()->exec('ROLLBACK');
            respond(413, ['error' => 'Your data is too large to save.']);
        }
        db()->prepare('
            INSERT INTO user_data (user_id, data, updated_at) VALUES (?, ?, ?)
            ON CONFLICT(user_id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at')
            ->execute([$user['id'], $json, time()]);
        db()->exec('COMMIT');
        respond(200, ['ok' => true]);

    case 'POST password':
        $user = require_user();
        $b = body();
        $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        if (!password_verify((string)($b['current'] ?? ''), $stmt->fetchColumn())) {
            respond(401, ['error' => 'Current password is wrong.']);
        }
        $next = (string)($b['next'] ?? '');
        if (strlen($next) < 8)   respond(400, ['error' => 'New password must be at least 8 characters.']);
        if (strlen($next) > 200) respond(400, ['error' => 'Password is too long.']);
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($next, PASSWORD_DEFAULT), $user['id']]);
        // Sign out every other device.
        db()->prepare('DELETE FROM sessions WHERE user_id = ? AND token_hash != ?')
            ->execute([$user['id'], hash('sha256', $_COOKIE[SESSION_COOKIE] ?? '')]);
        respond(200, ['ok' => true]);

    default:
        respond(404, ['error' => 'Unknown action.']);
}
