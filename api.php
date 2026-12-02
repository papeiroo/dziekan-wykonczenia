<?php
/**
 * Zaplecze panelu treści (admin.html).
 * Logowanie hasłem, zapis content.json z kopią zapasową, zmiana hasła.
 */
declare(strict_types=1);
date_default_timezone_set('Europe/Warsaw');

const CONTENT_FILE = __DIR__ . '/content.json';
const CONFIG_FILE  = __DIR__ . '/panel-config.php';
const DATA_DIR     = __DIR__ . '/panel-data';
const BACKUP_KEEP  = 40;          // ile ostatnich wersji trzymać
const MAX_BYTES    = 300000;      // limit rozmiaru treści
const MAX_FAILS    = 8;           // nieudane logowania z jednego IP…
const FAIL_WINDOW  = 900;         // …w ciągu 15 minut
const ALLOWED_KEYS = ['kontakt','termin','hero','uslugi','dlaczego','dbamy','proces','opinie'];

require CONFIG_FILE;

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('dzpanel');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

function out(array $a, int $code = 200): void {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}
function ensureDir(string $d): void { if (!is_dir($d)) @mkdir($d, 0750, true); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['ok' => false, 'error' => 'Niedozwolona metoda.'], 405);
$in  = json_decode(file_get_contents('php://input', false, null, 0, MAX_BYTES + 5000) ?: '', true);
if (!is_array($in)) out(['ok' => false, 'error' => 'Nieprawidłowe dane.'], 400);
$act = (string)($in['action'] ?? '');

$logged = !empty($_SESSION['dz_auth']);
function requireAuth(array $in): void {
    if (empty($_SESSION['dz_auth'])) out(['ok' => false, 'error' => 'Sesja wygasła. Zaloguj się ponownie.'], 401);
    $csrf = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!hash_equals((string)($_SESSION['dz_csrf'] ?? ''), $csrf)) out(['ok' => false, 'error' => 'Odśwież panel i spróbuj ponownie.'], 403);
}

// ── blokada po wielu nieudanych logowaniach ──
ensureDir(DATA_DIR . '/limits');
$failFile = DATA_DIR . '/limits/l_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x');
function fails(string $f): array {
    $now = time();
    return array_values(array_filter(array_map('intval', is_file($f) ? (array) file($f, FILE_IGNORE_NEW_LINES) : []), fn($t) => $t > $now - FAIL_WINDOW));
}

switch ($act) {

case 'status':
    out(['ok' => true, 'logged' => $logged, 'csrf' => $logged ? $_SESSION['dz_csrf'] : null]);

case 'login':
    $f = fails($failFile);
    if (count($f) >= MAX_FAILS) out(['ok' => false, 'error' => 'Za dużo nieudanych prób. Spróbuj ponownie za 15 minut.'], 429);
    $pw = (string)($in['password'] ?? '');
    if ($pw === '' || !password_verify($pw, PANEL_HASH)) {
        $f[] = time();
        @file_put_contents($failFile, implode("\n", $f), LOCK_EX);
        usleep(700000);
        out(['ok' => false, 'error' => 'Nieprawidłowe hasło.'], 401);
    }
    @unlink($failFile);
    session_regenerate_id(true);
    $_SESSION['dz_auth'] = true;
    $_SESSION['dz_csrf'] = bin2hex(random_bytes(24));
    out(['ok' => true, 'csrf' => $_SESSION['dz_csrf']]);

case 'logout':
    $_SESSION = [];
    session_destroy();
    out(['ok' => true]);

case 'save':
    requireAuth($in);
    $data = $in['data'] ?? null;
    if (!is_array($data) || array_is_list($data)) out(['ok' => false, 'error' => 'Nieprawidłowe dane.'], 400);
    foreach (array_keys($data) as $k) {
        if (!in_array($k, ALLOWED_KEYS, true)) out(['ok' => false, 'error' => 'Nieznana sekcja: ' . $k], 400);
    }
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    if (strlen($json) > MAX_BYTES) out(['ok' => false, 'error' => 'Za dużo treści.'], 413);

    // kopia zapasowa poprzedniej wersji
    ensureDir(DATA_DIR . '/backups');
    if (is_file(CONTENT_FILE)) {
        @copy(CONTENT_FILE, DATA_DIR . '/backups/content-' . date('Y-m-d_H-i-s') . '.json');
        $all = glob(DATA_DIR . '/backups/content-*.json') ?: [];
        sort($all);
        while (count($all) > BACKUP_KEEP) @unlink(array_shift($all));
    }
    $tmp = CONTENT_FILE . '.tmp';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, CONTENT_FILE)) {
        @unlink($tmp);
        out(['ok' => false, 'error' => 'Serwer nie pozwolił zapisać pliku content.json (uprawnienia).'], 500);
    }
    out(['ok' => true, 'saved' => date('H:i')]);

case 'backups':
    requireAuth($in);
    $all = glob(DATA_DIR . '/backups/content-*.json') ?: [];
    rsort($all);
    out(['ok' => true, 'list' => array_map(fn($p) => basename($p), array_slice($all, 0, BACKUP_KEEP))]);

case 'restore':
    requireAuth($in);
    $name = basename((string)($in['name'] ?? ''));
    $path = DATA_DIR . '/backups/' . $name;
    if (!preg_match('/^content-[\d_-]+\.json$/', $name) || !is_file($path)) out(['ok' => false, 'error' => 'Nie ma takiej kopii.'], 404);
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) out(['ok' => false, 'error' => 'Kopia jest uszkodzona.'], 500);
    out(['ok' => true, 'data' => $data]);

case 'password':
    requireAuth($in);
    $old = (string)($in['old'] ?? '');
    $new = (string)($in['new'] ?? '');
    if (!password_verify($old, PANEL_HASH)) out(['ok' => false, 'error' => 'Obecne hasło jest nieprawidłowe.'], 403);
    if (mb_strlen($new) < 10) out(['ok' => false, 'error' => 'Nowe hasło musi mieć co najmniej 10 znaków.'], 422);
    $hash = password_hash($new, PASSWORD_DEFAULT);
    $php  = "<?php\n// Hasło do panelu (admin.html) — zapisany jest tylko skrót, nie samo hasło.\nconst PANEL_HASH = " . var_export($hash, true) . ";\n";
    if (@file_put_contents(CONFIG_FILE, $php, LOCK_EX) === false) out(['ok' => false, 'error' => 'Nie udało się zapisać nowego hasła.'], 500);
    if (function_exists('opcache_invalidate')) @opcache_invalidate(CONFIG_FILE, true);
    out(['ok' => true]);

default:
    out(['ok' => false, 'error' => 'Nieznana akcja.'], 400);
}
