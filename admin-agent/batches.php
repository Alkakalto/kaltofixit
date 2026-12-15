<?php
declare(strict_types=1);

const BATCH_LIMIT = 100;
const BATCH_BYTES = 262144;
const BATCH_SERVICES = [
    'hemsidor' => 'Hemsidor & webbdesign',
    'modernisering' => 'Modernisering',
    'seo' => 'SEO & webboptimering',
    'webbunderhall' => 'Webbunderhåll',
    'webbhotell' => 'Webbhotell & publicering',
];

function batchId(mixed $value): string
{
    return is_string($value) && preg_match('/\A[a-f0-9]{24}\z/D', $value) ? $value : '';
}

function batchSendingReady(array $settings): bool
{
    return sendingReady($settings) && !empty($settings['sender_postal_address']);
}

function unsubscribeKey(string $secret, int $id, string $email): string
{
    return hash_hmac('sha256', "batch-unsubscribe-v1:$id:" . strtolower($email), $secret);
}

function readBatchCsv($file): array
{
    $header = fgets($file);
    if ($header === false) {
        throw new InvalidArgumentException('CSV-filen är tom.');
    }
    $header = preg_replace('/\A\xEF\xBB\xBF/', '', $header);
    $aliases = [
        'företag' => 'company', 'företagsnamn' => 'company', 'bolag' => 'company', 'company' => 'company',
        'webbplats' => 'website', 'hemsida' => 'website', 'website' => 'website',
        'e-post' => 'email', 'epost' => 'email', 'email' => 'email',
        'ort' => 'city', 'city' => 'city', 'bransch' => 'industry', 'industry' => 'industry',
        'samtycke' => 'consent', 'consent' => 'consent',
    ];
    $required = ['company', 'website', 'email'];
    $keys = [];
    foreach ([';', ',', "\t"] as $delimiter) {
        $columns = str_getcsv(rtrim($header, "\r\n"), $delimiter, '"', '');
        $keys = array_map(static function (mixed $column) use ($aliases): string {
            $column = strtolower(strtr(trim((string) $column), ['Ö' => 'ö', 'Ä' => 'ä', 'Å' => 'å']));
            return $aliases[$column] ?? '';
        }, $columns);
        if (!array_diff($required, $keys)) {
            break;
        }
    }
    if (array_diff($required, $keys) || in_array('', $keys, true) || count(array_unique($keys)) !== count($keys)) {
        throw new InvalidArgumentException('Använd kolumnerna företag, webbplats och e-post. Ort, bransch och samtycke är valfria.');
    }

    $limits = ['company' => 255, 'website' => 255, 'email' => 254, 'city' => 100, 'industry' => 100, 'consent' => 240];
    $rows = [];
    $rowNumber = 1;
    while (($values = fgetcsv($file, 0, $delimiter, '"', '')) !== false) {
        $rowNumber++;
        if ($values === [null]) {
            continue;
        }
        if (count($values) !== count($keys)) {
            throw new InvalidArgumentException("CSV-post $rowNumber har fel antal kolumner.");
        }
        $row = array_combine($keys, array_map('trim', $values)) + array_fill_keys(array_keys($limits), '');
        foreach ($limits as $key => $limit) {
            if (!preg_match('/\A[^\x00-\x1f]{0,' . $limit . '}\z/uD', $row[$key])) {
                throw new InvalidArgumentException("CSV-post $rowNumber innehåller ett ogiltigt eller för långt fält.");
            }
        }
        if ($row['company'] === '' || !validWebsite($row['website']) || !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("CSV-post $rowNumber behöver företagsnamn, giltig webbplats och e-postadress.");
        }
        if ($row['consent'] !== '' && strcasecmp($row['consent'], 'nej') !== 0
            && !preg_match('/\Aja:\s*\S.{2,}\z/iuD', $row['consent'])) {
            throw new InvalidArgumentException("CSV-post $rowNumber behöver tomt samtycke, NEJ eller JA: följt av ett underlag.");
        }
        if (count($rows) === BATCH_LIMIT) {
            throw new InvalidArgumentException('En batch får innehålla högst ' . BATCH_LIMIT . ' företag.');
        }
        $rows[] = $row;
    }
    if (!$rows) {
        throw new InvalidArgumentException('CSV-filen saknar företag.');
    }
    return $rows;
}

function importLeadBatch(PDO $pdo, string $title, array $upload): array
{
    $path = $upload['tmp_name'] ?? '';
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path)
        || !is_uploaded_file($path) || filesize($path) > BATCH_BYTES) {
        throw new InvalidArgumentException('Ladda upp en CSV-fil på högst 256 kB.');
    }
    $file = fopen($path, 'rb');
    if ($file === false) {
        throw new InvalidArgumentException('CSV-filen kunde inte läsas.');
    }
    try {
        $rows = readBatchCsv($file);
    } finally {
        fclose($file);
    }

    $id = bin2hex(random_bytes(12));
    $lock = salesLockName();
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute([$lock]);
    if ((int) $acquire->fetchColumn() !== 1) {
        throw new InvalidArgumentException('En körning pågår. Försök igen när den är klar.');
    }
    try {
        $pdo->beginTransaction();
        $lookup = $pdo->prepare("SELECT id, email, status, last_contacted FROM leads
            WHERE company_name = ? AND COALESCE(city, '') = ? ORDER BY id LIMIT 1 FOR UPDATE");
        $byEmail = $pdo->prepare('SELECT id FROM leads WHERE email = ? AND id <> ? LIMIT 1');
        $insert = $pdo->prepare("INSERT IGNORE INTO leads (company_name, website, email, city, industry, status) VALUES (?, ?, ?, ?, ?, 'new')");
        $fill = $pdo->prepare("UPDATE leads SET website = ?, email = ?, status = 'new' WHERE id = ?");
        $clearConsent = $pdo->prepare('DELETE FROM settings WHERE setting_key = ?');
        $saved = 0;
        foreach ($rows as $row) {
            $lookup->execute([$row['company'], $row['city']]);
            $existing = $lookup->fetch(PDO::FETCH_ASSOC);
            $leadId = (int) ($existing['id'] ?? 0);
            $byEmail->execute([$row['email'], $leadId]);
            if ($byEmail->fetchColumn()) {
                continue;
            }
            if ($existing) {
                if ($existing['last_contacted'] !== null || !in_array($existing['status'], ['new', 'no_email'], true)
                    || ($existing['email'] && strcasecmp($existing['email'], $row['email']) !== 0)
                    || getSetting($pdo, "batch-lead:$leadId") !== '' || getSetting($pdo, "mail:1:$leadId") !== '') {
                    continue;
                }
                $fill->execute([$row['website'], $row['email'], $leadId]);
            } else {
                $insert->execute([$row['company'], $row['website'], $row['email'], $row['city'], $row['industry']]);
                if ($insert->rowCount() !== 1) {
                    continue;
                }
                $leadId = (int) $pdo->lastInsertId();
            }
            setSetting($pdo, "batch-lead:$leadId", $id);
            if (strncasecmp($row['consent'], 'ja:', 3) === 0 && getSetting($pdo, mailSuppressionKey($row['email'])) === '') {
                setSetting($pdo, "consent:$leadId", gmdate('c') . ' | ' . trim(substr($row['consent'], 3)));
            } elseif (strcasecmp($row['consent'], 'nej') === 0) {
                $clearConsent->execute(["consent:$leadId"]);
            }
            $saved++;
        }
        if (!$saved) {
            throw new InvalidArgumentException('Ingen post importerades. Batchen innehöll redan registrerade företag eller adresser.');
        }
        setSetting($pdo, "batch:$id", json_encode(['title' => $title, 'created' => gmdate('c'), 'count' => $saved], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $pdo->commit();
        return [$id, $saved, count($rows) - $saved];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
}

function batchRecords(PDO $pdo, string $id): array
{
    $query = $pdo->prepare("SELECT l.*, c.setting_value AS consent, b.setting_value AS blocked,
        a.setting_value AS audit, e.setting_value AS problem, m.setting_value AS pending
        FROM settings membership
        JOIN leads l ON membership.setting_key = CONCAT('batch-lead:', l.id)
        LEFT JOIN settings c ON c.setting_key = CONCAT('consent:', l.id)
        LEFT JOIN settings b ON b.setting_key = CONCAT('block:', TRIM(TRAILING '=' FROM
            REPLACE(REPLACE(TO_BASE64(UNHEX(SHA2(LOWER(l.email), 256))), '+', '-'), '/', '_')))
        LEFT JOIN settings a ON a.setting_key = CONCAT('batch-audit:', l.id)
        LEFT JOIN settings e ON e.setting_key = CONCAT('batch-error:', l.id)
        LEFT JOIN settings m ON m.setting_key = CONCAT('mail:1:', l.id)
        WHERE membership.setting_key LIKE 'batch-lead:%' AND membership.setting_value = ?
        ORDER BY l.id");
    $query->execute([$id]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}
