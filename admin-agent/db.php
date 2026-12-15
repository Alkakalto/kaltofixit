<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$local = PHP_SAPI === 'cli-server' && in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true);
if (!$local && !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true) && PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('HTTPS krävs.');
}

$configPath = dirname(__DIR__, 2) . '/kaltofixit-private/admin-agent/config.php';
if ($local || PHP_SAPI === 'cli') {
    $configPath = __DIR__ . '/config.php';
}

function dbFailure(Throwable $error): void
{
    error_log('KaltoFixIT Admin: ' . get_class($error) . ' (' . $error->getCode() . ')');
    http_response_code(500);
    exit('Ett internt fel uppstod i KaltoFixIT Admin.');
}

set_exception_handler('dbFailure');
if (!is_file($configPath)) {
    http_response_code(503);
    exit('KaltoFixIT Admin saknar konfiguration.');
}
require $configPath;

function secretMatches(string $secret, mixed $candidate): bool
{
    return strlen($secret) >= 32 && is_string($candidate) && hash_equals($secret, $candidate);
}

$cronRequest = $cronRequest ?? false;
$discoveryOnly = $cronRequest && ($_GET['mode'] ?? null) === 'discovery';
$scheduled = $cronRequest && !$discoveryOnly && !in_array($_GET['mode'] ?? null, ['search', 'batch'], true)
    && secretMatches(CRON_SECRET, $_GET['key'] ?? null);
if (($discoveryOnly && empty($_SERVER['HTTP_X_KALTOFIXIT_SCHEDULER']))
    || ($cronRequest && !$discoveryOnly && !$scheduled && empty($_COOKIE['KALTOFIXITADMIN']))) {
    http_response_code(403);
    exit('Åtkomst nekad.');
}

if (PHP_SAPI !== 'cli' && !$scheduled && !$discoveryOnly && empty($publicUnsubscribe)) {
    session_name('KALTOFIXITADMIN');
    session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'cookie_path' => '/admin-agent/',
        'cookie_secure' => !$local,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
    ]);
}

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);

function getSetting(PDO $pdo, string $key): string
{
    $query = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $query->execute([$key]);
    return (string) $query->fetchColumn();
}

function setSetting(PDO $pdo, string $key, string $value): void
{
    $query = $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = ?');
    $query->execute([$key, $value, $value]);
}

function loggedIn(string $hash): bool
{
    return $hash !== '' && !empty($_SESSION['logged_in'])
        && ($_SESSION['expires'] ?? 0) > time()
        && hash_equals(hash('sha256', $hash), $_SESSION['password_version'] ?? '');
}

function validWebsite(string $url): bool
{
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $parts = parse_url($url);
    $scheme = strtolower($parts['scheme'] ?? '');
    return in_array($scheme, ['http', 'https'], true)
        && !isset($parts['user']) && !isset($parts['pass'])
        && (!isset($parts['port']) || $parts['port'] === ($scheme === 'https' ? 443 : 80));
}

function mailSuppressionKey(string $email): string
{
    return 'block:' . rtrim(strtr(base64_encode(hash('sha256', strtolower($email), true)), '+/', '-_'), '=');
}

function salesLockName(): string
{
    return 'kaltofixit:' . substr(hash('sha256', DB_NAME), 0, 40);
}

function mailSettings(PDO $pdo): array
{
    return $pdo->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN
        ('openai_api_key', 'google_places_key', 'resend_api_key', 'from_email', 'reply_to_email', 'sender_postal_address', 'system_prompt')")->fetchAll(PDO::FETCH_KEY_PAIR);
}

function sendingReady(array $settings): bool
{
    return SEND_EMAIL && !empty($settings['openai_api_key']) && !empty($settings['resend_api_key'])
        && filter_var($settings['from_email'] ?? '', FILTER_VALIDATE_EMAIL)
        && filter_var($settings['reply_to_email'] ?? '', FILTER_VALIDATE_EMAIL);
}
