<?php
/**
 * Formularz wyceny → e-mail do Daniela.
 * Odbiera JSON z index.html i wysyła wiadomość funkcją mail() serwera (LH.pl).
 */
declare(strict_types=1);
date_default_timezone_set('Europe/Warsaw');

// ── USTAWIENIA ─────────────────────────────────────────────
const MAIL_TO     = 'danieldziekanowski1@gmail.com';
const MAIL_FROM   = 'formularz@danielwykonczeniapodklucz.pl';   // adres w domenie strony
const FROM_NAME   = 'Strona danielwykonczeniapodklucz.pl';
const LIMIT_COUNT = 5;      // maks. zgłoszeń z jednego IP…
const LIMIT_SECS  = 600;    // …w ciągu 10 minut
// ───────────────────────────────────────────────────────────

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $a, int $code = 200): void {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}
function clean(string $s, int $max): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[^\P{C}\n]/u', '', $s) ?? '';   // usuń znaki sterujące poza \n
    return mb_substr(trim($s), 0, $max);
}
function oneLine(string $s, int $max): string {
    return clean(str_replace("\n", ' ', $s), $max);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    out(['ok' => false, 'error' => 'Niedozwolona metoda.'], 405);
}

$raw = file_get_contents('php://input', false, null, 0, 20000);
$in  = json_decode($raw ?: '', true);
if (!is_array($in)) out(['ok' => false, 'error' => 'Nieprawidłowe dane.'], 400);

// pułapka na boty: pole niewidoczne dla ludzi
if (!empty($in['website'])) out(['ok' => true]);

// prosty limit zgłoszeń z jednego IP
$dir = __DIR__ . '/panel-data/limits';
if (!is_dir($dir)) @mkdir($dir, 0750, true);
$ipKey = $dir . '/f_' . md5($_SERVER['REMOTE_ADDR'] ?? 'x');
$now   = time();
$hits  = array_filter(
    array_map('intval', is_file($ipKey) ? (array) file($ipKey, FILE_IGNORE_NEW_LINES) : []),
    fn($t) => $t > $now - LIMIT_SECS
);
if (count($hits) >= LIMIT_COUNT) {
    out(['ok' => false, 'error' => 'Za dużo zgłoszeń w krótkim czasie. Zadzwoń do nas lub spróbuj za kilka minut.'], 429);
}

$name    = oneLine((string)($in['name'] ?? ''), 100);
$phone   = oneLine((string)($in['phone'] ?? ''), 40);
$email   = oneLine((string)($in['email'] ?? ''), 120);
$city    = oneLine((string)($in['city'] ?? ''), 80);
$service = oneLine((string)($in['service'] ?? ''), 100);
$area    = oneLine((string)($in['area'] ?? ''), 20);
$start   = oneLine((string)($in['start'] ?? ''), 60);
$desc    = clean((string)($in['desc'] ?? ''), 3000);
$consent = !empty($in['consent']);

if ($phone === '' || !preg_match('/\d{3}/', $phone)) {
    out(['ok' => false, 'error' => 'Podaj numer telefonu.'], 422);
}
if (!$consent) {
    out(['ok' => false, 'error' => 'Zaznacz zgodę na kontakt.'], 422);
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $email = '';
}

$lines = [
    'Nowe zapytanie o wycenę ze strony danielwykonczeniapodklucz.pl',
    str_repeat('-', 48),
    'Imię i nazwisko: ' . ($name ?: '—'),
    'Telefon:         ' . $phone,
    'E-mail:          ' . ($email ?: '—'),
    'Miasto:          ' . ($city ?: '—'),
    'Usługa:          ' . ($service ?: '—'),
    'Powierzchnia:    ' . ($area !== '' ? $area . ' m²' : '—'),
    'Planowany start: ' . ($start ?: '—'),
    '',
    'Opis:',
    $desc !== '' ? $desc : '—',
    '',
    str_repeat('-', 48),
    'Wysłano: ' . date('d.m.Y H:i') . ' · zgoda na kontakt: tak',
];
if ($email !== '') $lines[] = 'Możesz odpowiedzieć bezpośrednio na tę wiadomość.';
$body = implode("\n", $lines) . "\n";

$subject = 'Zapytanie o wycenę: ' . ($service ?: 'remont') . ' — ' . ($name ?: $phone);
$enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';

$headers = [
    'From: ' . $enc(FROM_NAME) . ' <' . MAIL_FROM . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: danielwykonczeniapodklucz.pl',
];
if ($email !== '') {
    $headers[] = 'Reply-To: ' . ($name !== '' ? $enc($name) . ' ' : '') . '<' . $email . '>';
}

$sent = @mail(MAIL_TO, $enc($subject), $body, implode("\r\n", $headers), '-f' . MAIL_FROM);

if (!$sent) {
    out(['ok' => false, 'error' => 'Nie udało się wysłać wiadomości.'], 500);
}

$hits[] = $now;
@file_put_contents($ipKey, implode("\n", $hits), LOCK_EX);
out(['ok' => true]);
