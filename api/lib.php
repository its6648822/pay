<?php
/* תשתית השרת: הגדרות, מסד נתונים, הרשאות, חישובים וחתימת שלמות */
declare(strict_types=1);

const TYPES = [
    'quote'      => ['name' => 'הצעת מחיר',        'code' => 0,   'lines' => true,  'pay' => false, 'fiscal' => false, 'invoice' => false],
    'delivery'   => ['name' => 'תעודת משלוח',       'code' => 200, 'lines' => true,  'pay' => false, 'fiscal' => false, 'invoice' => false],
    'proforma'   => ['name' => 'חשבונית עסקה',      'code' => 300, 'lines' => true,  'pay' => false, 'fiscal' => false, 'invoice' => false],
    'tax'        => ['name' => 'חשבונית מס',        'code' => 305, 'lines' => true,  'pay' => false, 'fiscal' => true,  'invoice' => true],
    'taxreceipt' => ['name' => 'חשבונית מס / קבלה', 'code' => 320, 'lines' => true,  'pay' => true,  'fiscal' => true,  'invoice' => true],
    'credit'     => ['name' => 'חשבונית מס זיכוי',  'code' => 330, 'lines' => true,  'pay' => false, 'fiscal' => true,  'invoice' => true],
    'receipt'    => ['name' => 'קבלה',              'code' => 400, 'lines' => false, 'pay' => true,  'fiscal' => true,  'invoice' => false],
];
const PATUR_TYPES = ['receipt', 'proforma', 'quote', 'delivery'];
const PAY_METHODS = ['cash', 'check', 'credit', 'transfer', 'app', 'other'];
const SETTINGS_KEYS = ['bizName', 'bizType', 'taxId', 'address', 'phone', 'email', 'website', 'logo', 'vatRate',
    'allocThreshold', 'payDays', 'bank', 'footer', 'defaultNotes', 'lastBackup'];

class ApiError extends Exception {}

function cfg(?string $key = null) {
    static $c = null;
    if ($c === null) {
        $file = getenv('PAY_CONFIG') ?: __DIR__ . '/config.php';
        if (!is_file($file)) throw new ApiError('השרת עדיין לא הוגדר: חסר הקובץ api/config.php');
        $c = require $file;
    }
    return $key === null ? $c : ($c[$key] ?? null);
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $d = cfg('db');
    $pdo = new PDO($d['dsn'], $d['user'] ?? null, $d['pass'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if (is_mysql()) $pdo->exec("SET time_zone = '+00:00'");
    migrate($pdo);
    return $pdo;
}

function is_mysql(): bool { return str_starts_with(cfg('db')['dsn'], 'mysql:'); }

/* יצירת הטבלאות בפעם הראשונה */
function migrate(PDO $pdo): void {
    $my = is_mysql();
    $auto = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $text = $my ? 'LONGTEXT' : 'TEXT';
    $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (id $auto, username VARCHAR(100) NOT NULL UNIQUE, pass_hash VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kv (k VARCHAR(64) NOT NULL PRIMARY KEY, v $text NOT NULL)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (id VARCHAR(40) NOT NULL PRIMARY KEY, data $text NOT NULL, updated_at DATETIME NOT NULL)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS items (id VARCHAR(40) NOT NULL PRIMARY KEY, data $text NOT NULL, updated_at DATETIME NOT NULL)$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS docs (seq $auto, id VARCHAR(40) NOT NULL UNIQUE, type VARCHAR(20) NOT NULL, number INT NOT NULL,
        doc_date DATE NOT NULL, created_at DATETIME NOT NULL, payload $text NOT NULL, hash CHAR(64) NOT NULL, prev_hash CHAR(64) NOT NULL,
        print_count INT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'issued', pdf_file VARCHAR(255) NULL, pdf_sha256 CHAR(64) NULL,
        UNIQUE (type, number))$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit (id $auto, at DATETIME NOT NULL, kind VARCHAR(20) NOT NULL, doc_id VARCHAR(40) NOT NULL DEFAULT '', info TEXT, ip VARCHAR(45))$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (ip VARCHAR(45) NOT NULL, at DATETIME NOT NULL)$tail");
}

/* ---------- עזרים ---------- */
function now(): string { return gmdate('Y-m-d H:i:s'); }
function now_iso(): string { return gmdate('Y-m-d\TH:i:s.v\Z'); }
function r2($n): float { return round((float)$n + 0.0, 2); }
function num($v): float { return is_numeric(str_replace(',', '', (string)$v)) ? (float)str_replace(',', '', (string)$v) : 0.0; }
function str($v, int $max = 500): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function uid(): string { return base_convert((string)(int)(microtime(true) * 1000), 10, 36) . bin2hex(random_bytes(4)); }
function client_ip(): string { return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45); }

function kv_get(string $k, $default = null) {
    $st = db()->prepare('SELECT v FROM kv WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : json_decode($v, true);
}
function kv_set(string $k, $v): void {
    $j = json_encode($v, JSON_UNESCAPED_UNICODE);
    $sql = is_mysql() ? 'INSERT INTO kv (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)'
                      : 'INSERT INTO kv (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v';
    db()->prepare($sql)->execute([$k, $j]);
}

function audit(string $kind, string $docId = '', string $info = ''): void {
    db()->prepare('INSERT INTO audit (at, kind, doc_id, info, ip) VALUES (?, ?, ?, ?, ?)')
        ->execute([now(), $kind, $docId, mb_substr($info, 0, 1000), client_ip()]);
}

function settings(): array {
    $s = kv_get('settings', []);
    $def = ['bizName' => '', 'bizType' => 'morshe', 'taxId' => '', 'address' => '', 'phone' => '', 'email' => '', 'website' => '',
        'logo' => '', 'vatRate' => 18, 'allocThreshold' => 5000, 'payDays' => 30, 'bank' => '', 'footer' => '', 'defaultNotes' => '', 'lastBackup' => ''];
    return array_merge($def, is_array($s) ? $s : []);
}
function counters(): array {
    $c = kv_get('counters', []);
    foreach (array_keys(TYPES) as $t) if (empty($c[$t])) $c[$t] = 1;
    return $c;
}

/* ---------- HTTP ---------- */
function out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
}
function body(): array {
    $raw = file_get_contents('php://input');
    $j = json_decode($raw ?: '[]', true);
    return is_array($j) ? $j : [];
}

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_name('paysess');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'secure' => $secure, 'samesite' => 'Lax']);
    session_start();
}
function logged_in(): bool { start_session(); return !empty($_SESSION['uid']); }
function require_login(): void {
    if (!logged_in()) throw new ApiError('נדרשת התחברות', 401);
    // הגנת CSRF: בקשות שמשנות נתונים חייבות לכלול כותרת מותאמת שדפדפן לא שולח מאתר זר
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && ($_SERVER['HTTP_X_PAY'] ?? '') !== '1') throw new ApiError('בקשה לא מורשית', 403);
}

/* ---------- חישוב סכומים (זהה לחישוב בדפדפן) ---------- */
function calc_doc(array $d, bool $patur): array {
    $t = TYPES[$d['type']];
    $out = ['lines' => [], 'gross' => 0.0, 'discount' => 0.0, 'net' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'paid' => 0.0,
        'withholding' => r2(num($d['withholding'] ?? 0)), 'rate' => 0.0];
    $paid = 0.0;
    foreach ($d['payments'] ?? [] as $p) $paid += num($p['amount'] ?? 0);
    $out['paid'] = r2($paid);
    if (!$t['lines']) {
        $out['total'] = r2($out['paid'] + $out['withholding']);
        $out['net'] = $out['total'];
        return $out;
    }
    $rate = (!empty($d['vatExempt']) || $patur) ? 0.0 : num($d['vatRate'] ?? 0);
    $out['rate'] = $rate;
    foreach ($d['lines'] as $l) $out['lines'][] = r2(num($l['qty']) * num($l['price']) * (1 - num($l['disc'] ?? 0) / 100));
    $out['gross'] = r2(array_sum($out['lines']));
    $out['discount'] = r2($out['gross'] * num($d['discPct'] ?? 0) / 100);
    $after = r2($out['gross'] - $out['discount']);
    if (!empty($d['inclVat']) && $rate) {
        $out['total'] = $after;
        $out['net'] = r2($after / (1 + $rate / 100));
        $out['vat'] = r2($out['total'] - $out['net']);
    } else {
        $out['net'] = $after;
        $out['vat'] = r2($after * $rate / 100);
        $out['total'] = r2($out['net'] + $out['vat']);
    }
    return $out;
}

/* JSON קנוני: מפתחות ממוינים, כדי שהגיבוב יהיה יציב */
function canonical($v): string {
    if (is_array($v)) {
        if (array_is_list($v)) return '[' . implode(',', array_map('canonical', $v)) . ']';
        ksort($v, SORT_STRING);
        $parts = [];
        foreach ($v as $k => $x) $parts[] = json_encode((string)$k, JSON_UNESCAPED_UNICODE) . ':' . canonical($x);
        return '{' . implode(',', $parts) . '}';
    }
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}
function chain_hash(string $prev, string $payload): string { return hash('sha256', $prev . '|' . $payload); }

/* הצפנה סימטרית לאסימוני רשות המסים */
function seal_secret(string $plain): string {
    $key = hash('sha256', (string)cfg('secret'), true);
    $iv = random_bytes(12);
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}
function open_secret(string $sealed): ?string {
    $raw = base64_decode($sealed, true);
    if ($raw === false || strlen($raw) < 29) return null;
    $key = hash('sha256', (string)cfg('secret'), true);
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? null : $p;
}

function storage_dir(string $sub = ''): string {
    $dir = rtrim((string)(cfg('storage') ?: __DIR__ . '/storage'), '/') . ($sub ? '/' . $sub : '');
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new ApiError('לא ניתן ליצור את תיקיית האחסון');
    return $dir;
}

function fmt_date(string $iso): string {
    $p = explode('-', $iso);
    return count($p) === 3 ? "$p[2]/$p[1]/$p[0]" : $iso;
}
function money(float $n): string { return '₪' . number_format(r2($n), 2); }
