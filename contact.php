<?php
declare(strict_types=1);

// cPanel only: GitHub Pages cannot execute this endpoint.
date_default_timezone_set('America/Toronto');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, bool $ok, string $message): void
{
    http_response_code($status);
    if (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_SLASHES);
    } elseif ($ok) {
        header('Location: thanks.html', true, 303);
    } else {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Pro Wrenchers — Contact</title><body><h1>Unable to send your request</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p><p><a href="tel:+17052592101">Call +1 (705) 259-2101</a></p><p><a href="./#contact">Return to the form</a></p></body></html>';
    }
    exit;
}

const UNAVAILABLE = 'Your request was not sent. Please call (705) 259-2101 for a quote.';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, false, 'Please use the contact form or call (705) 259-2101.');
}

$config = [];
try {
    if (is_file(__DIR__ . '/config.php')) {
        $loaded = require __DIR__ . '/config.php';
        $config = is_array($loaded) ? $loaded : [];
    }
} catch (Throwable $e) {
    error_log('Pro Wrenchers contact: configuration unavailable.');
}
// Deliberately empty defaults. There is no guessed recipient or success fallback.
$to = $config['MAIL_TO'] ?? '';
$from = $config['MAIL_FROM'] ?? '';
function safeAddress($value): bool
{
    // Conservative ASCII mailbox syntax also makes the -f envelope safe.
    return is_string($value) && strlen($value) <= 254
        && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+\-]*@[A-Za-z0-9][A-Za-z0-9.\-]*\.[A-Za-z]{2,63}\z/D', $value) === 1
        && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
}
if (!safeAddress($to) || !safeAddress($from)) {
    respond(503, false, UNAVAILABLE);
}

if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 32768) {
    respond(413, false, 'The request is too large. Please shorten your message.');
}
$limits = ['name' => 120, 'email' => 254, 'phone' => 40, 'vehicle' => 160, 'service' => 120, 'message' => 5000, 'website' => 200, 'ts' => 20];
$input = [];
foreach ($limits as $key => $limit) {
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || strlen($value) > $limit || preg_match('//u', $value) !== 1) {
        respond(422, false, 'Please check the form fields and their lengths.');
    }
    $input[$key] = trim($value);
}
// Only these two spam signals get a deliberately quiet success. Config errors never do.
if ($input['website'] !== '' || (ctype_digit($input['ts']) && (int) $input['ts'] > time() - 3)) {
    respond(200, true, 'Thank you. Your request has been submitted.');
}
if (!safeAddress($input['email'])) {
    respond(422, false, 'Please enter a valid email address.');
}
foreach (['name', 'phone', 'vehicle', 'service'] as $key) {
    $input[$key] = trim((string) preg_replace('/[\x00-\x20\x7f]+/u', ' ', $input[$key]));
}
$input['message'] = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $input['message']));
if ($input['name'] === '' || $input['message'] === '' || !preg_match('/\A[+0-9(). xX#\-]{7,40}\z/D', $input['phone']) || preg_match_all('/[0-9]/', $input['phone']) < 7) {
    respond(422, false, 'Please provide your name, email, phone number, and message.');
}

// REMOTE_ADDR only: never trust caller-supplied forwarded headers.
$ratePath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pw-contact-' . hash('sha256', __DIR__ . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown')) . '.json';
$rate = @fopen($ratePath, 'c+');
if ($rate === false || !flock($rate, LOCK_EX)) {
    if (is_resource($rate)) { fclose($rate); }
    respond(503, false, UNAVAILABLE);
}
$times = json_decode(stream_get_contents($rate), true);
$times = is_array($times) ? array_values(array_filter($times, static function ($t): bool { return is_int($t) && $t > time() - 3600; })) : [];
$limit = $config['RATE_LIMIT_PER_HOUR'] ?? 5;
$limit = is_int($limit) && $limit > 0 && $limit <= 100 ? $limit : 5;
if (count($times) >= $limit) {
    flock($rate, LOCK_UN);
    fclose($rate);
    header('Retry-After: 3600');
    respond(429, false, 'Too many requests. Please call (705) 259-2101 for a quote.');
}
$times[] = time();
$rateData = json_encode($times);
$stored = rewind($rate) && ftruncate($rate, 0) && fwrite($rate, $rateData) === strlen($rateData) && fflush($rate);
flock($rate, LOCK_UN);
fclose($rate);
if (!$stored) { respond(503, false, UNAVAILABLE); }

function encodedHeader(string $text): string
{
    $text = trim((string) preg_replace('/[\x00-\x20\x7f]+/u', ' ', $text));
    // Keep the encoded word well within RFC line length limits.
    $text = function_exists('mb_strcut') ? mb_strcut($text, 0, 42, 'UTF-8') : substr($text, 0, 42);
    return '=?UTF-8?B?' . base64_encode($text) . '?=';
}
$displayName = is_string($config['MAIL_FROM_NAME'] ?? null) ? $config['MAIL_FROM_NAME'] : 'Pro Wrenchers';
$prefix = is_string($config['SUBJECT_PREFIX'] ?? null) ? $config['SUBJECT_PREFIX'] : 'Pro Wrenchers quote request';
$body = "New website quote request\n\n";
foreach (['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone', 'vehicle' => 'Vehicle', 'service' => 'Service', 'message' => 'Message'] as $key => $label) {
    $body .= $label . ': ' . $input[$key] . "\n";
}
$body .= "\nReceived: " . date('c') . "\n";
$headers = [
    'From' => encodedHeader($displayName) . ' <' . $from . '>',
    'Reply-To' => $input['email'],
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => 'base64',
];
try {
    $sent = @mail($to, encodedHeader($prefix), chunk_split(base64_encode($body)), $headers, '-f' . $from);
} catch (Throwable $e) {
    $sent = false;
}
if (!$sent) {
    error_log('Pro Wrenchers contact: local mail transport rejected request.');
    respond(503, false, UNAVAILABLE);
}
// mail() true means accepted by the local transport, not inbox delivery.
respond(200, true, 'Thank you. Your request has been submitted. Please call (705) 259-2101 if you need immediate assistance.');
