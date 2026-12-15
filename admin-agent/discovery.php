<?php
declare(strict_types=1);

const DISCOVERY_AUDIENCE = 'https://kaltofixit.se/admin-agent/cron.php?mode=discovery';
const DISCOVERY_WORKFLOW = 'Alkakalto/kaltofixit/.github/workflows/lead-discovery.yml@refs/heads/main';

function decodeTokenPart(string $part): string
{
    $decoded = base64_decode(strtr($part, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

function derValue(int $type, string $value): string
{
    $length = strlen($value);
    $size = $length < 128 ? chr($length) : ($length < 256 ? "\x81" . chr($length) : "\x82" . pack('n', $length));
    return chr($type) . $size . $value;
}

function githubSigningKey(array $key): string
{
    $modulus = decodeTokenPart((string) ($key['n'] ?? ''));
    $exponent = decodeTokenPart((string) ($key['e'] ?? ''));
    if (strlen($modulus) < 256 || strlen($modulus) > 512 || $exponent !== "\x01\x00\x01") {
        return '';
    }
    $rsa = derValue(0x30, derValue(0x02, "\0" . $modulus) . derValue(0x02, $exponent));
    $algorithm = hex2bin('300d06092a864886f70d0101010500');
    $publicKey = derValue(0x30, $algorithm . derValue(0x03, "\0" . $rsa));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($publicKey), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function validDiscoveryToken(string $token): bool
{
    if (!preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/D', $token) || strlen($token) > 12000) {
        return false;
    }
    [$encodedHeader, $encodedClaims, $signature] = explode('.', $token);
    $header = json_decode(decodeTokenPart($encodedHeader), true);
    $claims = json_decode(decodeTokenPart($encodedClaims), true);
    $now = time();
    if (($header['alg'] ?? null) !== 'RS256' || !is_string($header['kid'] ?? null)
        || ($claims['iss'] ?? null) !== 'https://token.actions.githubusercontent.com'
        || ($claims['aud'] ?? null) !== DISCOVERY_AUDIENCE
        || ($claims['repository_id'] ?? null) !== '1301425312'
        || ($claims['workflow_ref'] ?? null) !== DISCOVERY_WORKFLOW
        || ($claims['ref'] ?? null) !== 'refs/heads/main'
        || !in_array($claims['event_name'] ?? null, ['push', 'schedule', 'workflow_dispatch'], true)
        || !is_int($claims['exp'] ?? null) || !is_int($claims['nbf'] ?? null) || !is_int($claims['iat'] ?? null)
        || $claims['exp'] <= $now || $claims['nbf'] > $now + 15 || $claims['iat'] > $now + 15
        || $claims['iat'] < $now - 600 || $claims['exp'] > $now + 600) {
        return false;
    }
    [$status, $json] = curlRequest('https://token.actions.githubusercontent.com/.well-known/jwks', [], 5, 64 * 1024);
    if ($status !== 200 || !extension_loaded('openssl')) {
        throw new RuntimeException('GitHubs signeringsnycklar kunde inte användas.');
    }
    $keys = json_decode($json, true)['keys'] ?? [];
    foreach ($keys as $key) {
        if (($key['kid'] ?? null) === $header['kid'] && ($key['kty'] ?? null) === 'RSA') {
            $publicKey = githubSigningKey($key);
            return $publicKey !== '' && openssl_verify(
                "$encodedHeader.$encodedClaims", decodeTokenPart($signature), $publicKey, OPENSSL_ALGO_SHA256
            ) === 1;
        }
    }
    return false;
}

function osmQuote(string $text): string
{
    return json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function osmQuery(string $industry, string $city): string
{
    $job = strtolower(trim($industry));
    $categories = [
        'vvs' => ['craft', ['plumber', 'hvac']],
        'elektriker' => ['craft', ['electrician']],
        'snickare' => ['craft', ['carpenter', 'joiner']],
        'målare' => ['craft', ['painter']],
        'bilverkstad' => ['shop', ['car_repair']],
        'bygg' => ['office', ['construction_company']],
    ];
    $municipality = preg_replace('/\s+kommun$/iu', '', trim($city));
    $municipalityKey = strtolower($municipality);
    $municipalities = ['knivsta' => 397128, 'sigtuna' => 397127];
    $id = $municipalities[$municipalityKey] ?? null;
    $area = '(area.local)';
    $prefix = '';
    if ($municipalityKey === 'uppsala') {
        $area = '(59.77,17.50,59.94,17.81)';
    } elseif ($id !== null) {
        $area = '(area:' . (3600000000 + $id) . ')';
    } else {
        $areaName = osmQuote('^' . preg_quote($municipality, '/') . '( kommun)?$');
        $prefix = 'area["ISO3166-1"="SE"][admin_level=2]->.se;'
            . 'rel(area.se)["boundary"="administrative"]["admin_level"~"^(7|8)$"]["name"~' . $areaName . ',i];map_to_area->.local;';
    }

    $filters = '';
    if (isset($categories[$job])) {
        [$tag, $values] = $categories[$job];
        foreach ($values as $value) {
            $filters .= 'nwr[' . osmQuote($tag) . '=' . osmQuote($value) . ']["name"]' . $area . ';';
        }
        if ($job === 'vvs' && $municipalityKey === 'uppsala') {
            $filters .= 'nwr["name"~"VVS|rörservice|rörteknik|rörinstallation|rörmontage|rörmokar",i]' . $area . ';';
        }
    } else {
        $filters = 'nwr["name"~' . osmQuote(preg_quote($industry, '/')) . ',i][~"^(craft|office|shop|amenity)$"~"."]' . $area . ';';
    }
    return '[out:json][timeout:10];' . $prefix . '(' . $filters . ');out tags 75;';
}

function findBusinessEmail(string $text): string
{
    $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $text) ?? '';
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    preg_match_all('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $text, $matches);
    foreach ($matches[0] as $email) {
        if (preg_match('/\A(?:info|kontakt|offert|kundservice|kundtjanst|hello|contact|service|order|bokning)@/i', $email)
            && !preg_match('/\.(?:png|jpe?g)$|sentry|wixpress|example\.com/i', $email)
            && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $email;
        }
    }
    return '';
}

function discoverOsmLeads(PDO $pdo): void
{
    if (defined('OSM_DISCOVERY_ENABLED') && !OSM_DISCOVERY_ENABLED) {
        logStep('OpenStreetMap-sökningen är pausad.');
        return;
    }
    if (getSetting($pdo, 'osm:initialized') === '') {
        $pdo->beginTransaction();
        if ((int) $pdo->query('SELECT COUNT(*) FROM search_jobs')->fetchColumn() === 0) {
            $seed = $pdo->prepare('INSERT INTO search_jobs (industry, city) VALUES (?, ?)');
            foreach ([['Bilverkstad', 'Uppsala'], ['VVS', 'Knivsta'], ['VVS', 'Uppsala'], ['Bilverkstad', 'Sigtuna']] as $job) {
                $seed->execute($job);
            }
        }
        setSetting($pdo, 'osm:initialized', '1');
        $pdo->commit();
    }

    $job = $pdo->query("SELECT j.* FROM search_jobs j
        LEFT JOIN settings s ON s.setting_key = CONCAT('osm:retry:', j.id)
        WHERE j.is_active = 1 AND (j.last_run IS NULL OR j.last_run <= NOW() - INTERVAL 1 DAY)
        AND (s.setting_key IS NULL OR CAST(s.setting_value AS UNSIGNED) <= UNIX_TIMESTAMP())
        ORDER BY j.last_run ASC, j.id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$job) {
        logStep('Inget aktivt sökuppdrag är redo. Ett lyckat uppdrag väntar ett dygn och ett misslyckat försök väntar två minuter.');
        return;
    }

    $id = (int) $job['id'];
    $retryKey = "osm:retry:$id";
    setSetting($pdo, $retryKey, (string) (time() + 120));
    logStep("Söker i OpenStreetMap för uppdrag #$id.");
    $query = http_build_query(['data' => osmQuery($job['industry'], $job['city'])], '', '&', PHP_QUERY_RFC3986);
    $headers = ['Accept: application/json'];
    $options = [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'KaltoFixIT Admin/1.1 (+https://kaltofixit.se/)',
    ];
    $providers = [
        ['Dresel', 'https://ovp.dresel.systems/api/interpreter?' . $query, $options],
        ['Private.coffee', 'https://overpass.private.coffee/api/interpreter', [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $query,
            CURLOPT_HTTPHEADER => [...$headers, 'Content-Type: application/x-www-form-urlencoded'],
        ] + $options],
    ];
    $elements = null;
    foreach ($providers as [$name, $url, $request]) {
        try {
            [$status, $body] = curlRequest($url, $request, 13, 768 * 1024);
        } catch (RuntimeException $error) {
            logStep("$name: " . $error->getMessage());
            continue;
        }
        $result = json_decode($body, true);
        if ($status === 200 && is_array($result['elements'] ?? null) && !isset($result['remark'])) {
            $elements = $result['elements'];
            break;
        }
        logStep("$name returnerade ingen användbar sökrespons (HTTP $status).");
    }
    if ($elements === null) {
        throw new RuntimeException('OpenStreetMap-tjänsterna svarade inte med träffdata. Ett nytt försök kan göras efter två minuter.');
    }

    $existing = $pdo->prepare('SELECT id FROM leads WHERE company_name = ? AND city = ?');
    $insert = $pdo->prepare('INSERT IGNORE INTO leads (company_name, industry, city, website, email, status)
        VALUES (?, ?, ?, ?, ?, ?)');
    $saved = 0;
    foreach ($elements as $element) {
        if ($saved === 3) {
            break;
        }
        $tags = $element['tags'] ?? [];
        $name = trim((string) ($tags['name'] ?? ''));
        if (!preg_match('/\A.{1,255}\z/usD', $name)) {
            continue;
        }
        $existing->execute([$name, $job['city']]);
        if ($existing->fetchColumn()) {
            continue;
        }
        $website = trim((string) ($tags['contact:website'] ?? $tags['website'] ?? ''));
        $website = strlen($website) <= 255 && validWebsite($website) ? $website : '';
        $email = findBusinessEmail((string) ($tags['contact:email'] ?? $tags['email'] ?? ''));
        if ($email === '' && $website !== '') {
            $email = findBusinessEmail(websiteHtml($website));
        }

        $pdo->beginTransaction();
        $insert->execute([$name, $job['industry'], $job['city'], $website, $email, $email !== '' ? 'new' : 'no_email']);
        if ($insert->rowCount()) {
            setSetting($pdo, 'osm:lead:' . $pdo->lastInsertId(), '1');
            $saved++;
        }
        $pdo->commit();
    }
    $pdo->prepare('UPDATE search_jobs SET last_run = NOW() WHERE id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([$retryKey]);
    logStep("$saved nya leads sparade från OpenStreetMap.");
}
