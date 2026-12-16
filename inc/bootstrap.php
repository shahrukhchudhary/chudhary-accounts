<?php
// Common bootstrap: DB, session, auth, helpers
require_once __DIR__ . '/../db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

require_once __DIR__ . '/accounting.php';
require_once __DIR__ . '/layout.php';

// ---------- Settings ----------
function setting($key, $default = '') {
    global $pdo;
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach ($pdo->query("SELECT k, v FROM ca_settings") as $r) $cache[$r['k']] = $r['v'];
    }
    return (isset($cache[$key]) && $cache[$key] !== '') ? $cache[$key] : $default;
}
function save_setting($key, $value) {
    global $pdo;
    $pdo->prepare("INSERT INTO ca_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$key, $value]);
}

// ---------- Auth ----------
function current_user() {
    return $_SESSION['user'] ?? null;
}
function require_login() {
    if (!current_user()) { header('Location: login.php'); exit; }
}
function require_admin() {
    require_login();
    if (current_user()['role'] !== 'admin') { http_response_code(403); die('Admin only.'); }
}

// ---------- CSRF ----------
function csrf_token() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_field() {
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}
function check_csrf() {
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!hash_equals($_SESSION['csrf'] ?? '', $t)) { http_response_code(400); die('Session expired, please reload the page.'); }
}

// ---------- Helpers ----------
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function money($n) {
    $n = (float)$n;
    $neg = $n < 0; $n = abs($n);
    // South-Asian grouping: 12,34,567
    $int = (string)floor($n);
    $dec = round($n - floor($n), 2);
    $last3 = substr($int, -3);
    $rest = substr($int, 0, -3);
    if ($rest !== '' && $rest !== false) {
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $int = $rest . ',' . $last3;
    }
    $out = setting('currency', 'Rs') . ' ' . $int . ($dec > 0 ? substr(number_format($dec, 2), 1) : '');
    return $neg ? '-' . $out : $out;
}
function flash($msg = null, $type = 'ok') {
    if ($msg !== null) { $_SESSION['flash'][] = [$type, $msg]; return; }
    $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f;
}
function redirect($url) { header('Location: ' . $url); exit; }
function post($k, $d = '') { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : $d; }
function today() { return date('Y-m-d'); }

// ---------- Audit ----------
function audit($action, $details, $via = 'web') {
    global $pdo;
    $u = current_user();
    $actor = $via === 'cron' ? 'System' : ($u ? $u['name'] : 'System');
    if ($via === 'ai') $actor .= ' (AI agent)';
    $pdo->prepare("INSERT INTO ca_audit_log (user_id, actor, action, details, via) VALUES (?, ?, ?, ?, ?)")
        ->execute([$u['id'] ?? null, $actor, $action, mb_substr($details, 0, 500), $via]);
}
