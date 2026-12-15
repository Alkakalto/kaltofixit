<?php
declare(strict_types=1);

$publicUnsubscribe = true;
require __DIR__ . '/db.php';
require __DIR__ . '/batches.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Metoden stöds inte.');
}
header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Content-Type: text/html; charset=utf-8');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$key = $_GET['key'] ?? null;
$secret = getSetting($pdo, 'batch-unsubscribe-secret');
if ($id === false || $secret === '' || !is_string($key) || !preg_match('/\A[a-f0-9]{64}\z/D', $key)) {
    http_response_code(404);
    exit('Avregistreringslänken är ogiltig.');
}
if ($method === 'POST') {
    $pdo->beginTransaction();
}
try {
    $suffix = $method === 'POST' ? ' FOR UPDATE' : '';
    $read = $pdo->prepare('SELECT email FROM leads WHERE id = ?' . $suffix);
    $read->execute([$id]);
    $email = (string) $read->fetchColumn();
    $valid = $email !== '' && hash_equals(unsubscribeKey($secret, $id, $email), $key);
    if ($valid && $method === 'POST') {
        setSetting($pdo, mailSuppressionKey($email), gmdate('c'));
        $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute(["consent:$id"]);
        $pdo->prepare("UPDATE leads SET status = 'ignored' WHERE id = ?")->execute([$id]);
        $pdo->commit();
    }
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
if (!$valid) {
    http_response_code(404);
    exit('Avregistreringslänken är ogiltig.');
}
?>
<!doctype html>
<html lang="sv">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Avregistrering från KaltoFixIT</title></head>
<body>
<main>
    <?php if ($method === 'POST'): ?>
    <h1>Du är avregistrerad</h1>
    <p>Adressen är spärrad för framtida säljmejl från KaltoFixIT.</p>
    <?php else: ?>
    <h1>Avregistrering från KaltoFixIT</h1>
    <p>Vill du sluta få säljmejl från KaltoFixIT?</p>
    <form method="post"><button type="submit">Avregistrera</button></form>
    <?php endif; ?>
</main>
</body>
</html>
