<?php
/*
 * BodyLita — order.php V5 (préparation production, 2026-12-11). Remplace order.v4.php / order.v4-prod-candidate.php.
 * Offres, prix, quantités, règles de stock, doublons, QA et règle Lead navigateur : identiques à V4.
 *
 * Changements V5 :
 *  1) Aucune modification publique d'une commande. Une demande « صحّح المعلومات » (champ replaces) ne modifie rien,
 *     ne crée aucune commande, ne touche ni au stock ni au Lead : elle est notée dans data/correction-requests.csv.
 *     Les corrections se font par l'équipe de confirmation dans Sanadokom.
 *  2) Webhook conforme au contrat réel de Sanadokom POST /api/webhooks/orders (commit b4a4dcd) :
 *     webhookSecret, customerName, customerPhone, customerCity, customerAddress, customerNote,
 *     items[{sku, productName, quantity 1|2|5, unitPrice}], totalAmount 219|299|399, utm_*, eventId, fbp, fbc,
 *     client_ip_address, client_user_agent, event_source_url. Uniquement ces champs.
 *  3) Outbox persistante : chaque commande acceptée est écrite dans data/outbox/<id>.json (statut pending/sent/failed)
 *     AVANT tout appel réseau. Envoi immédiat, puis réessais automatiques (cron : php order.php --sync) avec backoff,
 *     verrou global (un seul envoi à la fois, jamais deux envois simultanés de la même commande), arrêt définitif après
 *     MAX_RETRY_AGE (< 24 h, fenêtre anti-doublon de Sanadokom) + alerte.
 *  4) Une panne Sanadokom ne fait perdre aucune commande (CSV + outbox), ne re-réserve jamais le stock
 *     (réservé une seule fois à l'acceptation) et ne crée pas de second Lead (Lead navigateur une seule fois ;
 *     Lead serveur envoyé par Sanadokom seulement pour une commande non DUPLICATE, avec eventId = numéro de commande).
 *  5) Secrets et chemins hors du code : fichier de config hors webroot (BL_CONFIG ou ../bodylita-config.php).
 *  6) Numéro de commande BL + AAMMJJ + 4 chiffres, unique (vérifié sous verrou), stable (= eventId).
 */

// ===== Configuration (valeurs réelles dans le fichier de config hors webroot, jamais ici) =====
$CFG = [];
$cfgPath = getenv('BL_CONFIG') ?: dirname(__DIR__) . '/bodylita-config.php';
if (is_file($cfgPath) && is_readable($cfgPath)) { $c = include $cfgPath; if (is_array($c)) $CFG = $c; }
function cfg(string $k, $def) { global $CFG; return array_key_exists($k, $CFG) ? $CFG[$k] : $def; }

const OFFERS = [                       // mêmes prix que index.html
    'single' => ['qty' => 1, 'price' => 219],
    'double' => ['qty' => 2, 'price' => 299],
];
const STOCK_REQUIRED = true;
const RATE_LIMIT     = 15;              // commandes max par IP client et par heure
const DUP_WINDOW     = 86400;           // même numéro en 24 h = doublon
const MAX_RETRY_AGE  = 72000;           // 20 h : au-delà, échec définitif + alerte (Sanadokom marque DUPLICATE sur 24 h)
const BACKOFF        = [60, 120, 300, 600, 1200, 1800, 3600];   // puis 3600 s
const MIN_FILL_SEC = 5; const MIN_PAGE_SEC = 10; const IP_PHONES_24H = 3;
const BAD_STATUS_RX = '/(fake|faux|refus|annul|retour|return|مزور|رفض|ملغ|رجع)/iu';

define('DATA_DIR',          rtrim((string)cfg('data_dir', __DIR__ . '/data'), '/'));
define('WEBHOOK_URL',       (string)cfg('sanadokom_url', ''));      // https://<domaine Sanadokom>/api/webhooks/orders
define('SANADOKOM_SECRET',  (string)cfg('sanadokom_secret', ''));   // webhookSecret du store BodyLita
define('SANADOKOM_SKU',     (string)cfg('sanadokom_sku', 'BL-ACNE-200'));
define('SANADOKOM_NAME',    (string)cfg('sanadokom_product_name', 'BodyLita Anti-Acné Body Wash 200 ml'));
define('SANADOKOM_SIMULATION', (bool)cfg('sanadokom_simulation', false)); // true = commandes « simulateur » (test prod)
define('TRUST_CLOUDFLARE',  (bool)cfg('trust_cloudflare', false));
define('ALERT_EMAIL',       (string)cfg('alert_email', ''));
date_default_timezone_set('Africa/Casablanca');

// ===== Outils =====
function clean($v, int $max = 200): string {
    $v = is_string($v) ? trim($v) : '';
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v);
    if ($v !== '' && strpbrk($v[0], '=+-@') !== false) $v = "'" . $v;   // anti formula injection (Excel)
    return mb_substr($v, 0, $max);
}
function plain(string $v): string { return ($v !== '' && $v[0] === "'" && strpbrk(substr($v, 1, 1), '=+-@') !== false) ? substr($v, 1) : $v; }
function normPhone(string $p): string {
    $p = preg_replace('/[^\d+]/', '', $p);
    if (str_starts_with($p, '+212'))      $p = '0' . substr($p, 4);
    elseif (str_starts_with($p, '00212')) $p = '0' . substr($p, 5);
    elseif (str_starts_with($p, '212') && strlen($p) === 12) $p = '0' . substr($p, 3);
    elseif (preg_match('/^[5-7]\d{8}$/', $p)) $p = '0' . $p;
    return $p;
}
function looksRandom(string $s, bool $allowDigits = false): bool {
    $l = mb_strtolower(trim($s));
    if ($l === '') return true;
    if (preg_match('/(test|asdf|qsdf|azer|qwer|wxcv|zxcv|hjkl|xxx|fake)/u', $l)) return true;
    if (preg_match('/(\p{L})\1{2,}/u', $l)) return true;
    if (!$allowDigits && preg_match('/\d/u', $l)) return true;
    foreach (preg_split('/[\s،,.\-]+/u', $l) as $w) if (preg_match('/^[a-z]{4,}$/', $w) && !preg_match('/[aeiouy]/', $w)) return true;
    return false;
}
function ensureDirs(): bool {
    foreach ([DATA_DIR, DATA_DIR . '/outbox'] as $d) if (!is_dir($d) && !@mkdir($d, 0750, true)) return false;
    $ht = DATA_DIR . '/.htaccess';   // si data/ reste dans le webroot (Apache) ; Nginx : voir procédure
    if (!is_file($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
    return true;
}
function atomicWrite(string $f, string $content, int $mode = 0640): bool {
    $tmp = $f . '.tmp' . getmypid() . random_int(100, 999);
    if (file_put_contents($tmp, $content) === false) return false;
    @chmod($tmp, $mode);
    return rename($tmp, $f);
}
function logLine(string $file, array $cols): void {
    @file_put_contents(DATA_DIR . '/' . $file, implode("\t", array_map(fn($c) => str_replace(["\t", "\n"], ' ', (string)$c), $cols)) . "\n", FILE_APPEND | LOCK_EX);
}
function alert(string $msg): void {
    logLine('alerts.log', [date('c'), $msg]);
    if (PHP_SAPI === 'cli') fwrite(STDERR, '[BodyLita ALERTE] ' . $msg . "\n");      // cron envoie la sortie par e-mail (MAILTO)
    if (ALERT_EMAIL !== '' && function_exists('mail')) @mail(ALERT_EMAIL, '[BodyLita] Alerte commandes', $msg);
}

// ===== Stock local (réservé une seule fois, sous le verrou du CSV) =====
$stockFile = DATA_DIR . '/stock.json';
function stockRead(string $f): ?int {
    if (!is_file($f)) return null;
    $j = json_decode((string)file_get_contents($f), true);
    return isset($j['units']) && is_numeric($j['units']) ? max(0, (int)$j['units']) : null;
}
function stockWrite(string $f, int $units): bool { return atomicWrite($f, json_encode(['units' => $units, 'updated' => date('c')])); }

// ===== Outbox Sanadokom =====
function outboxFile(string $id): string { return DATA_DIR . '/outbox/' . $id . '.json'; }
function outboxRead(string $id): ?array { $f = outboxFile($id); return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: null) : null; }
function outboxSave(array $rec): bool { return atomicWrite(outboxFile($rec['id']), json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)); }

/* Payload Sanadokom : uniquement les champs du contrat, sans le secret (ajouté à l'envoi). */
function buildPayload(array $o, string $offerK, array $extra): array {
    $q = (int)$o['quantity']; $p = (int)$o['price'];
    $note = 'Landing BodyLita · commande ' . $o['id'] . ' · offre ' . $offerK . ' (' . $q . ' × 200 ml = ' . $p . ' MAD)';
    if (plain($o['note']) !== '') $note .= ' · ' . plain($o['note']);
    if ($o['risk'] !== 'عادي') $note .= ' · À VÉRIFIER : ' . $o['risk_reasons'];
    return array_filter([
        'customerName' => plain($o['name']), 'customerPhone' => $o['phone'],
        'customerCity' => plain($o['city']), 'customerAddress' => plain($o['address']), 'customerNote' => $note,
        'items' => [['sku' => SANADOKOM_SKU, 'productName' => SANADOKOM_NAME, 'quantity' => $q, 'unitPrice' => round($p / $q, 2)]],
        'totalAmount' => $p,
        'utm_source' => plain($o['utm_source']), 'utm_campaign' => plain($o['utm_campaign']),
        'utm_content' => plain($o['utm_content']), 'utm_term' => plain($o['utm_term']),
        'eventId' => $o['id'],                                   // = eventID du Pixel navigateur
        'fbp' => $extra['fbp'] ?? '', 'fbc' => $extra['fbc'] ?? '',
        'client_ip_address' => $o['ip'], 'client_user_agent' => $extra['ua'] ?? '', 'event_source_url' => $extra['page'] ?? '',
    ], fn($v) => $v !== '' && $v !== null);
}

function backoff(int $attempts): int { return BACKOFF[min($attempts, count(BACKOFF)) - 1] ?? 3600; }

/* Un envoi pour une commande. Retourne true si le traitement doit continuer (false = Sanadokom saturé : 429). */
function deliver(array $rec): bool {
    $now = time();
    if (($rec['status'] ?? '') !== 'pending') return true;
    if ($now - (int)$rec['created_ts'] > MAX_RETRY_AGE) {
        $rec['status'] = 'failed'; $rec['failed_at'] = date('c'); outboxSave($rec);
        alert("ÉCHEC DÉFINITIF Sanadokom pour la commande {$rec['id']} après {$rec['attempts']} essais (dernier : {$rec['last_error']}). "
            . 'À saisir à la main dans Sanadokom depuis data/orders.csv, puis : php order.php --mark-sent ' . $rec['id']);
        return true;
    }
    if (WEBHOOK_URL === '' || SANADOKOM_SECRET === '' || !function_exists('curl_init')) {
        $rec['last_error'] = 'sanadokom_non_configure';
        if (empty($rec['alerted_config'])) { $rec['alerted_config'] = date('c'); alert("Sanadokom non configuré : commande {$rec['id']} en attente."); }
        outboxSave($rec); return false;
    }
    $payload = $rec['payload'] + ['webhookSecret' => SANADOKOM_SECRET];
    if (SANADOKOM_SIMULATION) $payload['simulation'] = true;
    $ch = curl_init(WEBHOOK_URL);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    $rec['attempts'] = (int)$rec['attempts'] + 1; $rec['last_attempt'] = date('c'); $rec['last_code'] = $code;
    $resp = is_string($body) ? json_decode($body, true) : null;
    if ($code >= 200 && $code < 300) {
        $rec['status'] = 'sent'; $rec['sent_at'] = date('c'); $rec['last_error'] = '';
        $rec['remote'] = ['orderNumber' => $resp['order']['orderNumber'] ?? null, 'status' => $resp['order']['status'] ?? null, 'id' => $resp['order']['id'] ?? null];
        outboxSave($rec);
        logLine('webhook.log', [date('c'), $rec['id'], 'SENT', $code, 'essai ' . $rec['attempts'], $rec['remote']['status'] ?? '']);
        if (($rec['remote']['status'] ?? '') === 'DUPLICATE' && $rec['attempts'] > 1)
            alert("Commande {$rec['id']} reçue par Sanadokom en DUPLICATE après réessai : un premier envoi a peut-être abouti malgré l'erreur. Vérifier et annuler le doublon dans Sanadokom (aucun Lead serveur pour un DUPLICATE).");
        return true;
    }
    $rec['last_error'] = $code ? ('HTTP ' . $code . (is_array($resp) && isset($resp['error']) ? ' ' . mb_substr((string)$resp['error'], 0, 120) : '')) : ('réseau: ' . mb_substr($err, 0, 120));
    $rec['next_at'] = $now + backoff($rec['attempts']);
    if (in_array($code, [400, 401, 404], true) && empty($rec['alerted_4xx'])) {
        $rec['alerted_4xx'] = date('c');
        alert("Sanadokom refuse la commande {$rec['id']} ({$rec['last_error']}) : secret, store ou champs à vérifier. Réessais maintenus.");
    }
    outboxSave($rec);
    logLine('webhook.log', [date('c'), $rec['id'], 'RETRY', $code, $rec['last_error'], 'prochain ' . date('H:i:s', $rec['next_at'])]);
    return $code !== 429;
}

/* Traite les commandes dues. Verrou global non bloquant : jamais deux expéditeurs en même temps. */
function processOutbox(?string $firstId = null, int $max = 50, int $waitSec = 0): array {
    $stats = ['sent' => 0, 'pending' => 0, 'failed' => 0, 'busy' => false];
    $lk = @fopen(DATA_DIR . '/outbox/.sender.lock', 'c');
    $got = $lk && flock($lk, LOCK_EX | LOCK_NB);
    for ($t = 0; !$got && $lk && $t < $waitSec * 5; $t++) { usleep(200000); $got = flock($lk, LOCK_EX | LOCK_NB); }
    if (!$got) { $stats['busy'] = true; return $stats; }   // l'autre expéditeur ou le cron s'en chargera
    $ids = [];
    if ($firstId) $ids[] = $firstId;
    foreach (glob(DATA_DIR . '/outbox/*.json') ?: [] as $f) { $id = basename($f, '.json'); if ($id !== $firstId) $ids[] = $id; }
    $n = 0;
    foreach ($ids as $id) {
        $rec = outboxRead($id);                       // relu sous verrou : état toujours à jour
        if (!$rec || $rec['status'] !== 'pending') continue;
        if ($id !== $firstId && (int)($rec['next_at'] ?? 0) > time()) continue;
        if (++$n > $max) break;
        if (!deliver($rec)) break;                     // 429 ou non configuré : on arrête ce passage
    }
    foreach (glob(DATA_DIR . '/outbox/*.json') ?: [] as $f) { $r = json_decode((string)file_get_contents($f), true); if (isset($r['status'], $stats[$r['status']])) $stats[$r['status']]++; }
    flock($lk, LOCK_UN); fclose($lk);
    return $stats;
}

function readCsvRows(string $csv): array {
    if (!is_file($csv)) return [];
    $fh = fopen($csv, 'r'); $rows = [];
    $bom = fread($fh, 3); if ($bom !== "\xEF\xBB\xBF") rewind($fh);
    $h = fgetcsv($fh);
    while ($h && ($r = fgetcsv($fh)) !== false) if (count($r) === count($h)) $rows[] = array_combine($h, $r);
    fclose($fh); return $rows;
}

// ===== Mode CLI : cron de reprise =====
if (PHP_SAPI === 'cli') {
    if (!ensureDirs()) { fwrite(STDERR, "data_dir inaccessible\n"); exit(2); }
    $cmd = $argv[1] ?? '--sync';
    if ($cmd === '--mark-sent' && !empty($argv[2])) {      // après saisie manuelle dans Sanadokom
        $rec = outboxRead($argv[2]); if (!$rec) { fwrite(STDERR, "inconnue\n"); exit(1); }
        $rec['status'] = 'sent'; $rec['sent_at'] = date('c'); $rec['manual'] = true; outboxSave($rec);
        logLine('webhook.log', [date('c'), $rec['id'], 'MANUAL', '', '', '']); echo "ok\n"; exit(0);
    }
    if ($cmd === '--sync') {
        // Réconciliation : commande du CSV (< 20 h, non QA) sans fichier outbox = recréée depuis le CSV
        foreach (readCsvRows(DATA_DIR . '/orders.csv') as $r) {
            if (!preg_match('/^BL\d{10}$/', $r['id'] ?? '') || is_file(outboxFile($r['id']))) continue;
            $ts = strtotime($r['date']); if (!$ts || time() - $ts > MAX_RETRY_AGE) continue;
            outboxSave(['id' => $r['id'], 'status' => 'pending', 'created' => date('c', $ts), 'created_ts' => $ts, 'attempts' => 0, 'next_at' => 0,
                'last_error' => '', 'recovered' => true, 'payload' => buildPayload($r, $r['offer'], [])]);
            alert("Commande {$r['id']} présente dans orders.csv sans outbox : recréée et mise en file.");
        }
    }
    $s = processOutbox(null, 200);
    if ($cmd === '--status') echo json_encode($s), "\n";
    exit(($s['failed'] ?? 0) > 0 ? 1 : 0);
}

// ===== Mode web =====
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
function out(int $code, array $body): void { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['stock'])) {
    $u = stockRead($stockFile);
    out(200, ['ok' => true, 'units' => $u ?? (STOCK_REQUIRED ? 0 : null), 'configured' => $u !== null, 'open' => (bool)cfg('orders_open', true)]);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['ok' => false, 'error' => 'method']);
$in = json_decode(file_get_contents('php://input', false, null, 0, 10000) ?: '', true);
if (!is_array($in)) out(400, ['ok' => false, 'error' => 'json']);
if (!empty($in['website'])) out(200, ['ok' => true, 'id' => 'BL' . date('ymd') . random_int(1000, 9999)]); // honeypot

if (!cfg('orders_open', true) && empty($in['qa'])) out(503, ['ok' => false, 'error' => 'closed']);

$name    = clean($in['name'] ?? '', 100);
$city    = clean($in['city'] ?? '', 80);
$address = clean($in['address'] ?? '', 250);
$offerK  = (string)($in['offer'] ?? '');
if (!array_key_exists($offerK, OFFERS)) out(422, ['ok' => false, 'error' => 'offer']);
$replace  = preg_match('/^BL\d{5,12}$/', (string)($in['replaces'] ?? '')) ? (string)$in['replaces'] : '';
$callTime = clean($in['call_time'] ?? '', 80);
$tFill = max(0, (int)($in['t_fill'] ?? 0)); $tPage = max(0, (int)($in['t_page'] ?? 0));
$phone = normPhone((string)($in['phone'] ?? ''));

if (mb_strlen($name) < 3 || mb_strlen($address) < 6
    || !preg_match('/^0[5-7]\d{8}$/', $phone)
    || preg_match('/^0(\d)\1{8}$/', $phone)
    || preg_match('/^0[5-7](?:12345678|87654321|0{8}|1{8})$/', $phone)) {
    out(422, ['ok' => false, 'error' => 'validation']);
}
if (!ensureDirs()) out(500, ['ok' => false, 'error' => 'storage']);

// rate limit (IP client)
$ip = (TRUST_CLOUDFLARE ? ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? null) : null) ?? $_SERVER['REMOTE_ADDR'] ?? '';
$rl = DATA_DIR . '/rl_' . hash('sha256', $ip) . '.json';
$now = time();
$hits = is_file($rl) ? (json_decode((string)file_get_contents($rl), true) ?: []) : [];
$hits = array_values(array_filter($hits, fn($t) => $t > $now - 3600));
if (count($hits) >= RATE_LIMIT) out(429, ['ok' => false, 'error' => 'rate']);
$hits[] = $now; file_put_contents($rl, json_encode($hits), LOCK_EX);

$qa = !empty($in['qa']);
$csv = DATA_DIR . ($qa ? '/orders-qa.csv' : '/orders.csv');
$cols = ['id','date','status','risk','risk_reasons','name','phone','city','address','offer','quantity','price','utm_source','utm_medium','utm_campaign','utm_content','utm_term','fbclid','ip','note'];

// 1) Demande de correction : rien n'est modifié, rien n'est créé (corrections par l'équipe dans Sanadokom)
if ($replace !== '') {
    $known = false;
    foreach (readCsvRows($csv) as $r) if (($r['id'] ?? '') === $replace) { $known = true; break; }
    if ($known) {
        logLine('correction-requests.csv', [date('Y-m-d H:i:s'), $replace, $name, $phone, $address, $offerK, $ip]);
        out(200, ['ok' => true, 'id' => $replace, 'duplicate' => true, 'updated' => false, 'track' => false, 'qa' => $qa, 'correction' => 'team']);
    }
    // identifiant inconnu : traité comme une commande normale ci-dessous
}

// blacklist
$blFile = DATA_DIR . '/blacklist.txt';
if (!is_file($blFile)) @file_put_contents($blFile, "# رقم فكل سطر (مثلاً 0612345678). السطور اللي كيبداو بـ # ما كيتحسبوش\n");
$blacklist = [];
foreach (@file($blFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim($line); if ($line === '' || $line[0] === '#') continue;
    $n = normPhone($line); if ($n !== '') $blacklist[$n] = true;
}

$fh = fopen($csv, 'c+');
if (!$fh) out(500, ['ok' => false, 'error' => 'storage']);
@chmod($csv, 0640);
flock($fh, LOCK_EX);
$rows = [];
rewind($fh);
$bom = fread($fh, 3); if ($bom !== "\xEF\xBB\xBF") rewind($fh);
$header = fgetcsv($fh);
$headerChanged = is_array($header) && $header !== [null] && $header !== $cols;
if (is_array($header) && $header !== [null]) {
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) !== count($header)) continue;
        $rows[] = array_merge(array_fill_keys($cols, ''), array_intersect_key(array_combine($header, $r), array_flip($cols)));
    }
}

// risque (signalé, jamais refusé)
$reasons = [];
if (isset($blacklist[$phone])) $reasons[] = 'فالبلاكليست';
foreach ($rows as $r) if ($r['phone'] === $phone && preg_match(BAD_STATUS_RX, $r['status'] . ' ' . $r['note'])) { $reasons[] = 'رفض ولا تلغى قبل'; break; }
if (str_starts_with($phone, '05')) $reasons[] = 'رقم فيكس 05';
if ($tFill > 0 && $tFill < MIN_FILL_SEC) $reasons[] = "عمّر الفورمولير ف{$tFill}ث";
elseif ($tPage > 0 && $tPage < MIN_PAGE_SEC) $reasons[] = "صيفط من بعد {$tPage}ث من الدخول";
if (looksRandom($name)) $reasons[] = 'اسم عشوائي';
$words = array_filter(preg_split('/[\s،,.\-]+/u', $address));
if (looksRandom($address, true) || mb_strlen($address) < 10 || count($words) < 3 || mb_strtolower($address) === mb_strtolower($name)) $reasons[] = 'عنوان ناقص';
$ipPhones = [$phone => true];
foreach ($rows as $r) if ($ip !== '' && $r['ip'] === $ip && strtotime($r['date']) > $now - DUP_WINDOW) $ipPhones[$r['phone']] = true;
if (count($ipPhones) >= IP_PHONES_24H) $reasons[] = count($ipPhones) . ' أرقام من نفس الـIP';
$risk = $reasons ? 'مشكوك' : 'عادي';

$o = OFFERS[$offerK];
$utm = is_array($in['utm'] ?? null) ? $in['utm'] : [];
$order = [
    'id' => '', 'date' => date('Y-m-d H:i:s'), 'status' => 'nouveau', 'risk' => $risk, 'risk_reasons' => implode(' | ', $reasons),
    'name' => $name, 'phone' => $phone, 'city' => $city, 'address' => $address,
    'offer' => $offerK, 'quantity' => $o['qty'], 'price' => $o['price'],
    'utm_source' => clean($utm['utm_source'] ?? '', 80), 'utm_medium' => clean($utm['utm_medium'] ?? '', 80),
    'utm_campaign' => clean($utm['utm_campaign'] ?? '', 120), 'utm_content' => clean($utm['utm_content'] ?? '', 120),
    'utm_term' => clean($utm['utm_term'] ?? '', 120), 'fbclid' => clean($utm['fbclid'] ?? '', 150), 'ip' => $ip,
    'note' => trim(($o['gift'] ?? '') . ($callTime !== '' ? ' | وقت الاتصال: ' . $callTime : ''), ' |'),
];

// doublon local : même numéro en 24 h => même id, rien de nouveau
$duplicate = false;
foreach ($rows as $r) {
    if ($r['phone'] === $phone && strtotime($r['date']) > $now - DUP_WINDOW && !preg_match(BAD_STATUS_RX, $r['status'])) { $duplicate = true; $order['id'] = $r['id']; break; }
}
if (!$duplicate) {
    $ids = array_flip(array_column($rows, 'id'));
    do { $order['id'] = 'BL' . date('ymd') . random_int(1000, 9999); }
    while (isset($ids[$order['id']]) || (!$qa && is_file(outboxFile($order['id']))));
}

// stock : réservé une seule fois, ici, sous le verrou
if (!$duplicate && !$qa) {
    $units = stockRead($stockFile);
    if ($units === null && STOCK_REQUIRED) { flock($fh, LOCK_UN); fclose($fh); out(503, ['ok' => false, 'error' => 'stock_config']); }
    if ($units !== null) {
        if ($order['quantity'] > $units) { flock($fh, LOCK_UN); fclose($fh); out(409, ['ok' => false, 'error' => 'stock', 'left' => $units]); }
        if (!stockWrite($stockFile, $units - $order['quantity'])) { flock($fh, LOCK_UN); fclose($fh); out(500, ['ok' => false, 'error' => 'storage']); }
    }
}

if (!$duplicate) {
    if ($headerChanged) {
        $rows[] = $order;
        ftruncate($fh, 0); rewind($fh); fwrite($fh, "\xEF\xBB\xBF"); fputcsv($fh, $cols);
        foreach ($rows as $r) fputcsv($fh, array_map(fn($c) => $r[$c] ?? '', $cols));
    } else {
        fseek($fh, 0, SEEK_END);
        if (ftell($fh) === 0) { fwrite($fh, "\xEF\xBB\xBF"); fputcsv($fh, $cols); }
        fputcsv($fh, array_map(fn($c) => $order[$c], $cols));
    }
    fflush($fh);
}
// outbox écrite AVANT de libérer le verrou et avant tout appel réseau
$queued = false;
if (!$duplicate && !$qa) {
    $queued = outboxSave(['id' => $order['id'], 'status' => 'pending', 'created' => date('c', $now), 'created_ts' => $now,
        'attempts' => 0, 'next_at' => 0, 'last_error' => '',
        'payload' => buildPayload($order, $offerK, ['fbp' => clean($in['fbp'] ?? '', 200), 'fbc' => clean($in['fbc'] ?? '', 300),
            'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400), 'page' => clean($in['page'] ?? '', 300)])]);
    if (!$queued) alert("Outbox non écrite pour {$order['id']} : la réconciliation (--sync) la recréera depuis orders.csv.");
}
flock($fh, LOCK_UN); fclose($fh);

// Lead navigateur : nouvelle commande, normale, hors QA (règle V4 inchangée). eventID = id.
$sendLead = !$duplicate && $risk === 'عادي' && !$qa;
$resp = ['ok' => true, 'id' => $order['id'], 'duplicate' => $duplicate, 'updated' => false, 'track' => $sendLead, 'qa' => $qa];

// Réponse au client d'abord (PHP-FPM), puis envoi Sanadokom : le client n'attend jamais Sanadokom
if ($queued && !cfg('worker', false)) {   // avec worker : envoi par --sync en boucle
    if (function_exists('fastcgi_finish_request')) {
        http_response_code(200); echo json_encode($resp, JSON_UNESCAPED_UNICODE); fastcgi_finish_request();
        processOutbox($order['id'], 5, 25); exit;
    }
    processOutbox($order['id'], 5, 12);
}
out(200, $resp);
