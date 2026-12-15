<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/batches.php';

const LEAD_LABELS = [
    'new' => 'Ny', 'no_email' => 'Saknar e-post', 'email_1_sent' => 'Första mejlet skickat',
    'followup_sent' => 'Uppföljd', 'replied' => 'Svarat', 'ignored' => 'Ignorerad',
];
const API_FIELDS = ['openai_api_key' => 'OpenAI', 'google_places_key' => 'Google Places', 'resend_api_key' => 'Resend'];

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field(string $key, int $max, bool $required = true): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || strlen($value) > $max * 4 || !preg_match('/\A.{0,' . $max . '}\z/usD', $value)) {
        throw new InvalidArgumentException('Ett fält är för långt eller har ogiltigt format.');
    }
    $value = trim($value);
    if ($required && $value === '') {
        throw new InvalidArgumentException('Fyll i alla obligatoriska fält.');
    }
    return $value;
}

function passwordField(string $name): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || strlen($value) > 72 || str_contains($value, "\0")) {
        throw new InvalidArgumentException('Lösenordet får innehålla högst 72 byte.');
    }
    return $value;
}

function newHash(): string
{
    $password = passwordField('password');
    if (!preg_match('/\A.{12,}\z/usD', $password)) {
        throw new InvalidArgumentException('Välj ett lösenord med minst 12 tecken.');
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

function startAdminSession(string $hash): void
{
    session_regenerate_id(true);
    $_SESSION = [
        'logged_in' => true,
        'password_version' => hash('sha256', $hash),
        'expires' => time() + 8 * 3600,
        'csrf' => bin2hex(random_bytes(32)),
    ];
}

function checkLoginAttempts(PDO $pdo): void
{
    $slot = 'login:' . substr(hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', ADMIN_SETUP_SECRET), 0, 3);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT IGNORE INTO settings VALUES (?, '')")->execute([$slot]);
        $read = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ? FOR UPDATE');
        $read->execute([$slot]);
        $window = (int) floor(time() / 300);
        [$previous, $attempts] = array_pad(explode(':', (string) $read->fetchColumn(), 2), 2, '0');
        $count = (int) $previous === $window ? (int) $attempts : 0;
        if ($count >= 8) {
            http_response_code(429);
            throw new InvalidArgumentException('För många försök. Vänta några minuter och försök igen.');
        }
        setSetting($pdo, $slot, $window . ':' . ($count + 1));
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function leadId(): int
{
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        throw new InvalidArgumentException('Ogiltigt id.');
    }
    return $id;
}

function validEmailField(string $name, bool $required = true): string
{
    $email = field($name, 254, $required);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Ange en giltig e-postadress.');
    }
    return $email;
}

function saveSettings(PDO $pdo): void
{
    $values = [
        'from_email' => validEmailField('from_email'),
        'reply_to_email' => validEmailField('reply_to_email'),
        'system_prompt' => field('system_prompt', 8000),
    ];
    if (isset($_POST['sender_postal_address'])) {
        $values['sender_postal_address'] = field('sender_postal_address', 255, false);
    }
    foreach (API_FIELDS as $key => $label) {
        $value = field($key, 512, false);
        if (isset($_POST['clear_' . $key])) {
            $values[$key] = '';
        } elseif ($value !== '') {
            if (preg_match('/\s|[^\x21-\x7e]/', $value)) {
                throw new InvalidArgumentException('API-nycklar får endast innehålla synliga ASCII-tecken.');
            }
            $values[$key] = $value;
        }
    }
    $pdo->beginTransaction();
    foreach ($values as $key => $value) {
        setSetting($pdo, $key, $value);
    }
    $pdo->commit();
}

function updateLead(PDO $pdo, string $action): string
{
    $id = leadId();
    $pdo->beginTransaction();
    $query = $pdo->prepare('SELECT email, last_contacted FROM leads WHERE id = ? FOR UPDATE');
    $query->execute([$id]);
    $lead = $query->fetch(PDO::FETCH_ASSOC);
    if (!$lead) {
        throw new InvalidArgumentException('Leaden finns inte längre.');
    }
    $consentKey = "consent:$id";
    $email = (string) $lead['email'];
    if ($action === 'consent') {
        if ($email === '' || getSetting($pdo, mailSuppressionKey($email)) !== '') {
            throw new InvalidArgumentException('Samtycke kräver en e-postadress utan registrerad avregistrering.');
        }
        setSetting($pdo, $consentKey, gmdate('c') . ' | ' . field('consent_reference', 240));
        $message = 'Samtycket sparades.';
    } else {
        $status = field('status', 20);
        if (!in_array($status, ['new', 'ignored', 'replied'], true)) {
            throw new InvalidArgumentException('Ogiltig status.');
        }
        if ($status === 'new' && ($email === '' || $lead['last_contacted'] !== null || getSetting($pdo, mailSuppressionKey($email)) !== '')) {
            throw new InvalidArgumentException('Leaden kan inte läggas tillbaka i utskickskön.');
        }
        if (isset($_POST['unsubscribe']) && $email !== '') {
            setSetting($pdo, mailSuppressionKey($email), gmdate('c'));
            $status = 'ignored';
        }
        if ($status === 'ignored') {
            $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$consentKey]);
        }
        $pdo->prepare('UPDATE leads SET status = ? WHERE id = ?')->execute([$status, $id]);
        $message = 'Statusen uppdaterades.';
    }
    $pdo->commit();
    return $message;
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
$hash = getSetting($pdo, 'admin_password_hash');
$authenticated = loggedIn($hash);
$creating = $hash === '';
$alert = $_SESSION['notice'] ?? '';
unset($_SESSION['notice']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!secretMatches($csrf, $_POST['csrf'] ?? null)) {
            http_response_code(403);
            throw new InvalidArgumentException('Sessionen har ändrats. Ladda om sidan och försök igen.');
        }
        $action = field('action', 30);
        if (!$authenticated) {
            checkLoginAttempts($pdo);
            if ($creating && $action === 'setup') {
                if (!secretMatches(ADMIN_SETUP_SECRET, $_POST['setup_secret'] ?? null)) {
                    throw new InvalidArgumentException('Installationskoden är ogiltig eller saknas i konfigurationen.');
                }
                $hash = newHash();
                $update = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'admin_password_hash' AND setting_value = ''");
                $update->execute([$hash]);
                if ($update->rowCount() !== 1) {
                    throw new InvalidArgumentException('Installationen har redan slutförts. Ladda om sidan.');
                }
            } elseif ($action !== 'login' || !password_verify(passwordField('password'), $hash)) {
                throw new InvalidArgumentException('Lösenordet stämmer inte.');
            }
            startAdminSession($hash);
            header('Location: index.php', true, 303);
            exit;
        }

        $section = 'overview';
        $returnBatch = '';
        switch ($action) {
            case 'logout':
                if (($_GET['logout'] ?? null) !== '1') {
                    throw new InvalidArgumentException('Ogiltig begäran.');
                }
                $cookie = session_get_cookie_params();
                setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $cookie['path'],
                    'secure' => $cookie['secure'], 'httponly' => true, 'samesite' => 'Strict']);
                $_SESSION = [];
                session_destroy();
                header('Location: index.php', true, 303);
                exit;
            case 'add_job':
                $pdo->prepare('INSERT INTO search_jobs (industry, city) VALUES (?, ?)')
                    ->execute([field('industry', 100), field('city', 100)]);
                $alert = 'Sökuppdraget lades till.';
                $section = 'jobs';
                break;
            case 'delete_job':
                $pdo->prepare('DELETE FROM search_jobs WHERE id = ?')->execute([leadId()]);
                $alert = 'Sökuppdraget togs bort.';
                $section = 'jobs';
                break;
            case 'add_lead':
                $website = field('website', 255, false);
                $email = validEmailField('email', false);
                if ($website !== '' && !validWebsite($website)) {
                    throw new InvalidArgumentException('Ange en giltig webbplatsadress som börjar med https:// eller http://.');
                }
                $insert = $pdo->prepare('INSERT INTO leads (company_name, industry, city, website, email, status) VALUES (?, ?, ?, ?, ?, ?)');
                try {
                    $insert->execute([field('company_name', 255), field('industry', 100, false),
                        field('city', 100), $website, $email, $email === '' ? 'no_email' : 'new']);
                } catch (PDOException $exception) {
                    if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                        throw $exception;
                    }
                    throw new InvalidArgumentException('Företaget finns redan för den här orten.');
                }
                $alert = 'Leaden lades till.';
                break;
            case 'status':
            case 'consent':
                $alert = updateLead($pdo, $action);
                $returnBatch = batchId($_POST['batch'] ?? null);
                if ($returnBatch !== '') {
                    $section = 'batch';
                }
                break;
            case 'import_batch':
            case 'import_and_send':
                if ($action === 'import_and_send' && !batchSendingReady(mailSettings($pdo))) {
                    throw new InvalidArgumentException('Batchutskick är pausade eller saknar avsändarkonfiguration.');
                }
                [$returnBatch, $added, $duplicates] = importLeadBatch($pdo, field('batch_title', 100), $_FILES['batch_csv'] ?? []);
                $alert = "Importerade $added företag. $duplicates redan registrerade poster hoppades över.";
                $section = 'batch';
                if ($action === 'import_and_send') {
                    $_SESSION['batch_start'] = $returnBatch;
                }
                break;
            case 'settings':
                saveSettings($pdo);
                $alert = 'Inställningarna sparades.';
                $section = 'settings';
                break;
            case 'password':
                checkLoginAttempts($pdo);
                if (!password_verify(passwordField('current_password'), $hash)) {
                    throw new InvalidArgumentException('Det nuvarande lösenordet stämmer inte.');
                }
                $newHash = newHash();
                $update = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'admin_password_hash' AND setting_value = ?");
                $update->execute([$newHash, $hash]);
                if ($update->rowCount() !== 1) {
                    throw new InvalidArgumentException('Lösenordet har ändrats. Logga in igen.');
                }
                startAdminSession($newHash);
                $alert = 'Lösenordet ändrades.';
                $section = 'settings';
                break;
            default:
                throw new InvalidArgumentException('Okänd åtgärd.');
        }
        $_SESSION['notice'] = $alert;
        $query = $returnBatch === '' ? '' : '?batch=' . $returnBatch;
        header('Location: index.php' . $query . '#' . $section, true, 303);
        exit;
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $exception->getMessage();
    }
}

if ($authenticated) {
    $stats = $pdo->query('SELECT status, COUNT(*) FROM leads GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $leads = $pdo->query("SELECT l.*, c.setting_value AS consent, b.setting_value AS blocked, osm.setting_value AS osm_source,
        m1.setting_value AS first_pending, m2.setting_value AS followup_pending
        FROM leads l
        LEFT JOIN settings c ON c.setting_key = CONCAT('consent:', l.id)
        LEFT JOIN settings b ON b.setting_key = CONCAT('block:', TRIM(TRAILING '=' FROM
            REPLACE(REPLACE(TO_BASE64(UNHEX(SHA2(LOWER(l.email), 256))), '+', '-'), '/', '_')))
        LEFT JOIN settings m1 ON m1.setting_key = CONCAT('mail:1:', l.id)
        LEFT JOIN settings m2 ON m2.setting_key = CONCAT('mail:2:', l.id)
        LEFT JOIN settings osm ON osm.setting_key = CONCAT('osm:lead:', l.id)
        ORDER BY l.created_at DESC, l.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    $jobs = $pdo->query('SELECT * FROM search_jobs ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $settings = mailSettings($pdo);
    $batches = $pdo->query("SELECT SUBSTRING(setting_key, 7) AS id, setting_value AS metadata
        FROM settings WHERE setting_key LIKE 'batch:%'
        ORDER BY JSON_UNQUOTE(JSON_EXTRACT(setting_value, '$.created')) DESC, setting_key DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
    $batch = batchId($_GET['batch'] ?? null);
    $batchInfo = $batch === '' ? null : json_decode(getSetting($pdo, "batch:$batch"), true);
    $batchRows = is_array($batchInfo) ? batchRecords($pdo, $batch) : [];
    $batchCanSend = batchSendingReady($settings);
    $batchStartsSending = $batch !== '' && ($_SESSION['batch_start'] ?? '') === $batch;
    if ($batchStartsSending) {
        unset($_SESSION['batch_start']);
    }
}

$nonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'; worker-src 'self'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'");
header('Content-Type: text/html; charset=utf-8');
$token = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
?>
<!doctype html>
<html lang="sv">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#101a2d">
<meta name="apple-mobile-web-app-capable" content="yes">
<link rel="manifest" href="manifest.json">
<link rel="icon" href="icon-192.png" type="image/png">
<link rel="apple-touch-icon" href="icon-192.png">
<title>KaltoFixIT Admin</title>
<style nonce="<?= h($nonce) ?>">
@font-face{font-family:Manrope;src:url(../assets/manrope.woff2) format("woff2");font-weight:200 800;font-display:swap}
:root{color-scheme:dark;--bg:#101a2d;--panel:#17243a;--line:#344563;--text:#f1f5ff;--muted:#b7c5df;--accent:#a9d8ff;--ink:#132238;--error:#ffb5a8;font-family:Manrope,system-ui,sans-serif}
*,*::before,*::after{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);line-height:1.55}
[hidden]{display:none!important}
a{color:var(--accent);text-underline-offset:.2em}
:focus-visible{outline:3px solid #fbd386;outline-offset:3px}
.wrap{width:min(1120px,100% - 2rem);margin-inline:auto}
.top{border-bottom:1px solid var(--line);background:#121e33}
.top .wrap,.hero,.heading{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap}
.top .wrap{padding:.8rem 0}
.brand{display:flex;align-items:center;gap:.65rem;color:var(--text);font-weight:800;text-decoration:none}
.brand img{border-radius:8px}
.modules,.sections{display:flex;gap:.3rem;flex-wrap:wrap;align-items:center}
.modules span,.modules a,.sections a{padding:.45rem .7rem;border-radius:.5rem;font-size:.92rem}
.modules span{color:var(--muted)}
.modules a,.sections a{text-decoration:none}
[aria-current]{background:#263e5a;color:var(--text);font-weight:800}
main{padding:1.55rem 0 3rem}
.hero{margin:0 0 1.15rem;align-items:end}
h1,h2,h3,p{margin:0}
h1{font-size:clamp(2rem,4vw,3rem);line-height:1.1;letter-spacing:-.04em}
h2{font-size:1.42rem;line-height:1.25}
h3{font-size:1.12rem}
.muted,small{color:var(--muted)}
.sections{border-bottom:1px solid var(--line);padding-bottom:.8rem;margin-bottom:1rem}
.panel,.metric{background:var(--panel);border:1px solid var(--line);border-radius:.8rem;padding:clamp(.85rem,2vw,1.35rem)}
.panel+.panel,.notice+.panel{margin-top:1rem}
.panel>h2,.panel>h3,.panel>p,.heading{margin-bottom:.8rem}
.panel code{overflow-wrap:anywhere}
.auth{max-width:29rem;margin:clamp(1rem,9vh,7rem) auto 0}
.auth h1{font-size:2rem;margin-bottom:1rem}
.metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.65rem;margin-bottom:1rem}
.metric dt{color:var(--muted);font-size:.87rem}
.metric dd{margin:.12rem 0 0;font-size:1.75rem;font-weight:800}
.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.8rem}
.stack{display:grid;gap:.8rem}
label{display:grid;gap:.25rem;font-weight:700}
input,textarea,select,button{font:inherit}
input:not([type=checkbox]),textarea,select{min-width:0;width:100%;border:1px solid #526686;border-radius:.45rem;background:#111b2d;color:var(--text);padding:.55rem .65rem}
textarea{resize:vertical;min-height:8rem}
button{cursor:pointer;border:1px solid var(--accent);border-radius:.48rem;background:var(--accent);color:var(--ink);font-weight:800;padding:.54rem .8rem}
button.secondary{border-color:#617b9f;background:transparent;color:var(--text)}
button:disabled{opacity:.65;cursor:wait}
.action{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap}
.check{display:flex;align-items:center;font-size:.88rem;font-weight:500;gap:.45rem}
.notice{border-left:3px solid var(--accent);padding:.55rem .8rem;margin:0 0 1rem;overflow-wrap:anywhere}
.error{border-color:var(--error);color:var(--error)}
.list{list-style:none;padding:0;margin:0}
.item{padding:.75rem 0;border-top:1px solid var(--line);overflow-wrap:anywhere}
.item:last-child{padding-bottom:0}
.item summary{cursor:pointer;padding:.2rem 0}
.item summary small,.item summary .pill{margin-inline-start:.35rem}
.row{display:flex;justify-content:space-between;align-items:baseline;gap:.7rem;flex-wrap:wrap}
.item-body{margin:.75rem 0 .25rem;padding-left:.9rem;border-left:2px solid var(--line)}
.pill{display:inline-block;font-size:.84rem;color:var(--accent);background:#243a55;border-radius:.4rem;padding:.1rem .42rem}
pre{white-space:pre-wrap;overflow-wrap:anywhere;margin:.45rem 0;background:#111b2d;border:1px solid var(--line);border-radius:.4rem;padding:.7rem}
#run-log{max-height:18rem;overflow:auto}
@media(max-width:640px){.top .wrap{align-items:start}.modules{order:3;flex-basis:100%}.wrap{width:calc(100% - 1.25rem)}.grid{grid-template-columns:1fr}.metrics{grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
</head>
<body>
<header class="top">
    <div class="wrap">
        <a class="brand" href="index.php"><img src="icon-192.png" width="36" height="36" alt="">KaltoFixIT Admin</a>
        <?php if ($authenticated): ?>
        <nav class="modules" aria-label="Moduler">
            <a href="index.php#overview" aria-current="page">Säljagent</a>
            <span aria-disabled="true">Kunder · Kommer</span>
            <span aria-disabled="true">Offerter &amp; fakturor · Kommer</span>
        </nav>
        <form method="post" action="?logout=1"><?= $token ?><button class="secondary" name="action" value="logout">Logga ut</button></form>
        <?php endif; ?>
    </div>
</header>
<main class="wrap">
<?php if (!$authenticated): ?>
    <section class="panel auth" aria-labelledby="access-heading">
        <h1 id="access-heading"><?= $creating ? 'Skapa adminlösenord' : 'Logga in' ?></h1>
        <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>
        <form class="stack" method="post" action="index.php">
            <?= $token ?>
            <?php if ($creating): ?>
            <label>Installationskod<input type="password" name="setup_secret" autocomplete="off" required></label>
            <?php endif; ?>
            <label>Lösenord<input type="password" name="password" autocomplete="<?= $creating ? 'new-password' : 'current-password' ?>" maxlength="72" <?= $creating ? 'minlength="12"' : '' ?> required></label>
            <div><button name="action" value="<?= $creating ? 'setup' : 'login' ?>"><?= $creating ? 'Skapa lösenord' : 'Logga in' ?></button></div>
        </form>
    </section>
<?php else: ?>
    <div class="hero"><h1>Säljagent</h1></div>
    <nav class="sections" aria-label="Säljagentens vyer">
        <a href="#batch">Batchimport</a><a href="#overview">Översikt &amp; leads</a><a href="#jobs">Sökuppdrag</a><a href="#manual">Manuell lead</a><a href="#settings">Inställningar</a>
    </nav>
    <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($alert !== ''): ?><p class="notice" role="status"><?= h($alert) ?></p><?php endif; ?>

    <section id="overview" data-section aria-labelledby="overview-heading">
        <div class="heading">
            <h2 id="overview-heading">Översikt &amp; leads</h2>
            <div class="action">
                <button type="button" class="secondary" data-run="search" data-csrf="<?= h($csrf) ?>">Kör företagssökning</button>
                <button type="button" data-run="engine" data-csrf="<?= h($csrf) ?>">Kör säljmotorn nu</button>
            </div>
        </div>
        <div id="run-result" class="notice" hidden>
            <p id="run-status" role="status"></p>
            <pre id="run-log" tabindex="0" aria-label="Körningslogg"></pre>
            <a id="reload-overview" href="index.php#overview">Ladda om översikten</a>
        </div>
        <dl class="metrics">
            <?php foreach (['new' => 'Nya', 'email_1_sent' => 'Skickade', 'followup_sent' => 'Uppföljda', 'replied' => 'Svarade'] as $status => $label): ?>
            <div class="metric"><dt><?= h($label) ?></dt><dd><?= h($stats[$status] ?? 0) ?></dd></div>
            <?php endforeach; ?>
        </dl>
        <div class="panel">
            <h3>Senaste leads</h3>
            <?php if (!$leads): ?><p class="muted">Inga leads ännu. Lägg till ett företag för att börja.</p><?php endif; ?>
            <ul class="list">
            <?php foreach ($leads as $lead): ?>
                <li class="item"><details>
                    <summary>
                        <strong><?= h($lead['company_name']) ?></strong>
                        <small><?= h(implode(' · ', array_filter([$lead['industry'], $lead['city']]))) ?></small>
                        <span class="pill"><?= h(LEAD_LABELS[$lead['status']] ?? 'Okänd') ?></span>
                    </summary>
                    <div class="item-body stack">
                        <p><?= h($lead['email'] ?: 'E-postadress saknas') ?>
                        <?php if ($lead['website'] && validWebsite($lead['website'])): ?>
                            · <a href="<?= h($lead['website']) ?>" target="_blank" rel="noopener noreferrer">Webbplats</a>
                        <?php endif; ?></p>
                        <?php if ($lead['osm_source']): ?><p class="muted">Källa: <a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors</a> (ODbL)</p><?php endif; ?>
                        <form class="action" method="post" action="index.php#overview">
                            <?= $token ?><input type="hidden" name="id" value="<?= h($lead['id']) ?>"><input type="hidden" name="action" value="status">
                            <label>Ny status<select name="status"><option value="replied">Svarat</option><option value="ignored">Ignorerad</option><option value="new">Ny</option></select></label>
                            <button class="secondary" type="submit">Spara status</button>
                            <?php if ($lead['email'] && !$lead['blocked']): ?>
                                <button class="secondary" name="unsubscribe" value="1">Avregistrera adressen</button>
                            <?php endif; ?>
                        </form>
                        <?php if ($lead['blocked']): ?>
                            <p class="muted">Adressen är avregistrerad.</p>
                        <?php elseif ($lead['consent']): ?>
                            <p class="muted">Samtycke registrerat · <?= h($lead['consent']) ?></p>
                        <?php elseif ($lead['email'] && $lead['status'] === 'new'): ?>
                            <form class="action" method="post" action="index.php#overview">
                                <?= $token ?><input type="hidden" name="id" value="<?= h($lead['id']) ?>">
                                <label>Underlag för uttryckligt samtycke<input name="consent_reference" maxlength="240" required></label>
                                <button class="secondary" name="action" value="consent">Registrera samtycke</button>
                            </form>
                        <?php endif; ?>
                        <?php if ($lead['first_pending'] || $lead['followup_pending']): ?>
                            <p class="notice">Utskicket väntar på bekräftelse från Resend. Kontrollera leverantörens logg vid kvarstående fel.</p>
                        <?php endif; ?>
                        <?php foreach (['generated_email' => 'Första mejlet', 'followup_email' => 'Uppföljning'] as $key => $label): ?>
                            <?php if ($lead[$key]): ?><details><summary><?= h($label) ?></summary><pre><?= h($lead[$key]) ?></pre></details><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </details></li>
            <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section id="batch" data-section aria-labelledby="batch-heading">
        <div class="panel">
            <h2 id="batch-heading">Batchimport</h2>
            <p class="muted">Ladda upp en UTF-8-fil med högst <?= BATCH_LIMIT ?> företag. Använd kolumnerna <code>företag;webbplats;epost;ort;bransch;samtycke</code>. Ort, bransch och samtycke är valfria.</p>
            <p class="muted">Ange <code>JA: följt av underlag</code> bara för adresser som uttryckligen har tackat ja. Formuläret för utskick använder också tidigare registrerade samtycken.</p>
            <form method="post" id="batch-upload" class="stack" action="index.php#batch" enctype="multipart/form-data">
                <?= $token ?>
                <div class="grid">
                    <label>Batchnamn<input name="batch_title" maxlength="100" required></label>
                    <label>CSV-fil<input name="batch_csv" type="file" accept=".csv,.tsv,text/csv,text/tab-separated-values" required></label>
                </div>
                <div class="action">
                    <button class="secondary" name="action" value="import_batch">Importera batch</button>
                    <button name="action" value="import_and_send" <?= $batchCanSend ? '' : 'disabled' ?>>Importera, analysera och skicka</button>
                </div>
            </form>
        </div>
        <?php if ($batches): ?>
        <div class="panel">
            <h3>Sparade batcher</h3>
            <ul class="list">
            <?php foreach ($batches as $item): $metadata = json_decode($item['metadata'], true); ?>
                <li class="item row">
                    <a href="?batch=<?= h($item['id']) ?>#batch" <?= $batch === $item['id'] ? 'aria-current="page"' : '' ?>><?= h($metadata['title'] ?? 'Batch') ?></a>
                    <small><?= h($metadata['count'] ?? 0) ?> företag · <?= h(substr($metadata['created'] ?? '', 0, 10)) ?></small>
                </li>
            <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
        <?php if (is_array($batchInfo)): ?>
        <div class="panel" id="selected-batch" data-batch="<?= h($batch) ?>" data-csrf="<?= h($csrf) ?>" <?= $batchStartsSending ? 'data-start-sending' : '' ?>>
            <div class="heading">
                <h3><?= h($batchInfo['title']) ?></h3>
                <div class="action">
                    <button class="secondary" type="button" data-batch-action="analyze">Analysera batch</button>
                    <button type="button" data-batch-action="send" <?= $batchCanSend ? '' : 'disabled' ?>>Analysera och skicka batch</button>
                </div>
            </div>
            <?php if (!$batchCanSend): ?><p class="muted">Batchutskick kräver aktiverade utskick, API-nycklar och en fullständig avsändare med postadress.</p><?php endif; ?>
            <div id="batch-result" class="notice" hidden>
                <p id="batch-status" role="status"></p>
                <pre id="batch-log" tabindex="0" aria-label="Batchlogg"></pre>
                <button class="secondary" type="button" id="refresh-batch">Uppdatera batchen</button>
            </div>
            <ul class="list">
            <?php foreach ($batchRows as $lead): $audit = json_decode((string) $lead['audit'], true); ?>
                <li class="item" data-lead-id="<?= h($lead['id']) ?>" data-ready="<?= $lead['status'] === 'new' && !$lead['last_contacted'] ? '1' : '0' ?>" data-audited="<?= is_array($audit) ? '1' : '0' ?>">
                    <details>
                        <summary><strong><?= h($lead['company_name']) ?></strong>
                            <span class="pill"><?= h(LEAD_LABELS[$lead['status']] ?? 'Okänd') ?></span>
                            <?php if ($lead['blocked']): ?><small>Avregistrerad</small>
                            <?php elseif (!$lead['consent']): ?><small>Samtycke saknas</small><?php endif; ?>
                            <?php if ($lead['problem']): ?><small>Åtgärd krävs</small><?php endif; ?>
                        </summary>
                        <div class="item-body stack">
                            <p><?= h($lead['email']) ?> · <a href="<?= h($lead['website']) ?>" target="_blank" rel="noopener noreferrer">Webbplats</a></p>
                            <?php if ($lead['problem']): ?><p class="notice error"><?= h($lead['problem']) ?></p><?php endif; ?>
                            <?php if ($lead['pending']): ?><p class="muted">Utskicket väntar på bekräftelse från Resend.</p><?php endif; ?>
                            <?php if ($audit): ?>
                                <div><strong>Webbgranskning</strong><p><?= h($audit['analysis']) ?></p></div>
                                <?php if ($audit['service']): ?>
                                    <div><strong><?= h(BATCH_SERVICES[$audit['service']] ?? 'Mejlutkast') ?></strong>
                                    <pre><?= h($audit['subject'] . "\n\n" . $audit['body']) ?></pre></div>
                                <?php else: ?><p class="muted">Analysen behöver en manuell bedömning före utskick.</p><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($lead['status'] === 'new' && !$lead['blocked'] && !$lead['consent']): ?>
                            <form class="action" method="post" action="?batch=<?= h($batch) ?>#batch">
                                <?= $token ?><input type="hidden" name="id" value="<?= h($lead['id']) ?>">
                                <input type="hidden" name="batch" value="<?= h($batch) ?>">
                                <label>Underlag för uttryckligt samtycke<input name="consent_reference" maxlength="240" required></label>
                                <button class="secondary" name="action" value="consent">Registrera samtycke</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </details>
                </li>
            <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
    </section>

    <section id="jobs" data-section aria-labelledby="jobs-heading">
        <div class="panel">
            <h2 id="jobs-heading">Sökuppdrag</h2>
            <p class="muted">Sökningen använder <a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors</a> (ODbL). Ange ett svenskt kommunnamn i fältet Ort.</p>
            <?php if (!PLACES_STORAGE_LICENSED): ?><p class="muted">Google Places-importen är pausad.</p><?php endif; ?>
            <form class="stack" method="post" action="index.php#jobs">
                <?= $token ?>
                <div class="grid">
                    <label>Bransch<input name="industry" placeholder="VVS" maxlength="100" required></label>
                    <label>Ort<input name="city" placeholder="Knivsta" maxlength="100" required></label>
                </div>
                <div><button name="action" value="add_job">Lägg till sökuppdrag</button></div>
            </form>
        </div>
        <div class="panel">
            <h3>Befintliga uppdrag</h3>
            <?php if (!$jobs): ?><p class="muted">Inga sökuppdrag ännu.</p><?php endif; ?>
            <ul class="list">
            <?php foreach ($jobs as $job): ?>
                <li class="item row">
                    <div><strong><?= h($job['industry'] . ' · ' . $job['city']) ?></strong>
                    <div class="muted"><?= $job['is_active'] ? 'Aktivt' : 'Pausat' ?> · <?= h($job['last_run'] ?? 'Ej kört') ?></div></div>
                    <form method="post" action="index.php#jobs">
                        <?= $token ?><input type="hidden" name="id" value="<?= h($job['id']) ?>">
                        <button class="secondary" name="action" value="delete_job" aria-label="<?= h('Ta bort ' . $job['industry'] . ' i ' . $job['city']) ?>">Ta bort</button>
                    </form>
                </li>
            <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section id="manual" data-section aria-labelledby="manual-heading">
        <div class="panel">
            <h2 id="manual-heading">Manuell lead</h2>
            <form class="stack" method="post" action="index.php#manual">
                <?= $token ?>
                <div class="grid">
                    <label>Företagsnamn<input name="company_name" maxlength="255" required></label>
                    <label>Ort<input name="city" maxlength="100" required></label>
                    <label>Bransch<input name="industry" maxlength="100"></label>
                    <label>Webbplats<input name="website" type="url" maxlength="255"></label>
                    <label>E-post<input name="email" type="email" maxlength="254"></label>
                </div>
                <div><button name="action" value="add_lead">Lägg till lead</button></div>
            </form>
        </div>
    </section>

    <section id="settings" data-section aria-labelledby="settings-heading">
        <div class="panel">
            <h2 id="settings-heading">Inställningar</h2>
            <p class="muted">Automatiska utskick är <?= SEND_EMAIL ? 'aktiverade' : 'pausade' ?> i serverkonfigurationen.</p>
            <form class="stack" method="post" action="index.php#settings">
                <?= $token ?>
                <div class="grid">
                    <?php foreach (API_FIELDS as $key => $label): ?>
                    <div>
                        <label><?= h($label) ?> API-nyckel<input type="password" name="<?= h($key) ?>" autocomplete="new-password" maxlength="512" placeholder="<?= !empty($settings[$key]) ? 'Sparad nyckel' : 'Ingen nyckel sparad' ?>"></label>
                        <?php if (!empty($settings[$key])): ?><label class="check"><input type="checkbox" name="<?= h('clear_' . $key) ?>">Rensa sparad nyckel</label><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <label>Avsändaradress<input type="email" name="from_email" maxlength="254" value="<?= h($settings['from_email'] ?? '') ?>" required></label>
                    <label>Svarsadress<input type="email" name="reply_to_email" maxlength="254" value="<?= h($settings['reply_to_email'] ?? '') ?>" required></label>
                </div>
                <label>Postadress för batchutskick<input name="sender_postal_address" maxlength="255" value="<?= h($settings['sender_postal_address'] ?? '') ?>"></label>
                <label>Systemprompt<textarea name="system_prompt" maxlength="8000" required><?= h($settings['system_prompt'] ?? '') ?></textarea></label>
                <div><button name="action" value="settings">Spara inställningar</button></div>
            </form>
        </div>
        <div class="panel">
            <h3>Byt adminlösenord</h3>
            <form class="stack" method="post" action="index.php#settings">
                <?= $token ?>
                <div class="grid">
                    <label>Nuvarande lösenord<input type="password" name="current_password" autocomplete="current-password" maxlength="72" required></label>
                    <label>Nytt lösenord<input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
                </div>
                <div><button class="secondary" name="action" value="password">Byt lösenord</button></div>
            </form>
        </div>
    </section>
<?php endif; ?>
</main>
<script nonce="<?= h($nonce) ?>">
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('./sw.js').catch(() => {});
}
const links = [...document.querySelectorAll('.sections a')];
const sections = [...document.querySelectorAll('[data-section]')];
function showSection() {
    const active = sections.find(section => '#' + section.id === location.hash) ?? sections[0];
    for (const section of sections) section.hidden = section !== active;
    for (const link of links) {
        if (link.hash === '#' + active?.id) link.setAttribute('aria-current', 'location');
        else link.removeAttribute('aria-current');
    }
}
window.addEventListener('hashchange', showSection);
showSection();

const runButtons = [...document.querySelectorAll('[data-run]')];
async function runTask(button) {
    const output = document.querySelector('#run-log');
    const status = document.querySelector('#run-status');
    document.querySelector('#run-result').hidden = false;
    for (const control of runButtons) control.disabled = true;
    output.textContent = '';
    const searchOnly = button.dataset.run === 'search';
    status.textContent = searchOnly ? 'Företagssökningen körs …' : 'Säljmotorn körs …';
    try {
        const response = await fetch(searchOnly ? './cron.php?mode=search' : './cron.php', {
            method: 'POST',
            headers: { 'X-CSRF-Token': button.dataset.csrf },
            cache: 'no-store'
        });
        if (response.body) {
            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            while (true) {
                const chunk = await reader.read();
                if (chunk.done) break;
                output.textContent += decoder.decode(chunk.value, { stream: true });
                output.scrollTop = output.scrollHeight;
            }
            output.textContent += decoder.decode();
        } else {
            output.textContent = await response.text();
        }
        const finished = searchOnly ? 'Sökningen är klar.' : 'Körningen är klar.';
        status.textContent = response.ok && output.textContent.includes(finished)
            ? finished : 'Körningen slutfördes med en avvikelse. Se loggen.';
    } catch {
        status.textContent = 'Anslutningen bröts.';
    } finally {
        for (const control of runButtons) control.disabled = false;
    }
}
for (const button of runButtons) button.addEventListener('click', () => runTask(button));
document.querySelector('#reload-overview')?.addEventListener('click', event => {
    event.preventDefault();
    window.location.reload();
});

const selectedBatch = document.querySelector('#selected-batch');
document.querySelector('#batch-upload')?.addEventListener('submit', event => {
    if (event.submitter?.value === 'import_and_send'
        && !window.confirm('Importera filen, analysera företagen och skicka mejl till godkända mottagare i batchen?')) {
        event.preventDefault();
    }
});
if (selectedBatch) {
    const buttons = [...selectedBatch.querySelectorAll('[data-batch-action]')].filter(button => !button.disabled);
    const output = document.querySelector('#batch-log');
    const status = document.querySelector('#batch-status');
    document.querySelector('#refresh-batch').addEventListener('click', () => window.location.reload());

    async function runBatch(operation, alreadyConfirmed = false) {
        const rows = [...selectedBatch.querySelectorAll('[data-lead-id][data-ready="1"]')]
            .filter(row => operation === 'send' || row.dataset.audited === '0');
        if (operation === 'send' && rows.length && !alreadyConfirmed
            && !window.confirm('Starta analys och skicka mejl till godkända mottagare i den här batchen?')) return;
        document.querySelector('#batch-result').hidden = false;
        output.textContent = '';
        if (!rows.length) {
            status.textContent = 'Inga företag återstår för den här åtgärden.';
            return;
        }
        for (const button of buttons) button.disabled = true;
        const totals = { analyzed: 0, sent: 0, skipped: 0, failed: 0 };
        try {
            for (const [index, row] of rows.entries()) {
                status.textContent = 'Bearbetar företag ' + (index + 1) + ' av ' + rows.length + ' …';
                const url = './cron.php?mode=batch&batch=' + encodeURIComponent(selectedBatch.dataset.batch);
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': selectedBatch.dataset.csrf },
                    body: new URLSearchParams({ lead: row.dataset.leadId, operation }),
                    cache: 'no-store'
                });
                if (response.status === 403) throw new Error('Sessionen har upphört. Logga in och fortsätt batchen.');
                if (response.status === 409) throw new Error('En annan körning pågår. Fortsätt batchen när den är klar.');
                const result = await response.json();
                if (!response.ok || !(result.state in totals)) throw new Error(result.message || 'Batchen pausades.');
                totals[result.state]++;
                if (result.state === 'sent') row.dataset.ready = '0';
                if (result.state === 'analyzed') row.dataset.audited = '1';
                const company = row.querySelector('summary strong').textContent;
                output.textContent += company + ' · ' + result.message + '\n';
                output.scrollTop = output.scrollHeight;
            }
            status.textContent = 'Klart. ' + totals.analyzed + ' analyserade, ' + totals.sent + ' skickade, '
                + totals.skipped + ' överhoppade, ' + totals.failed + ' med fel.';
        } catch (error) {
            status.textContent = error.message || 'Batchen pausades. Redan sparat arbete finns kvar.';
        } finally {
            for (const button of buttons) button.disabled = false;
        }
    }

    for (const button of buttons) button.addEventListener('click', () => runBatch(button.dataset.batchAction));
    if (selectedBatch.hasAttribute('data-start-sending')) runBatch('send', true);
}
</script>
</body>
</html>
