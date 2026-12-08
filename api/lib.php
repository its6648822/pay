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

/* יצירת הטבלאות ושדרוג מבנה הנתונים. גרסה 2: כמה עסקים נפרדים באותה מערכת */
const SCHEMA_VERSION = 2;

function migrate(PDO $pdo): void {
    $my = is_mysql();
    $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS meta (k VARCHAR(64) NOT NULL PRIMARY KEY, v VARCHAR(255) NOT NULL)$tail");
    $v = (int)($pdo->query("SELECT v FROM meta WHERE k = 'schema'")->fetchColumn() ?: 0);
    if ($v >= SCHEMA_VERSION) return;

    // נעילה: רק בקשה אחת משדרגת בכל רגע
    if ($my) $pdo->query("SELECT GET_LOCK('pay_migrate', 60)")->fetchColumn(); else $pdo->exec('BEGIN IMMEDIATE');
    try {
        $v = (int)($pdo->query("SELECT v FROM meta WHERE k = 'schema'")->fetchColumn() ?: 0);
        if ($v < SCHEMA_VERSION) {
            $auto = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
            $text = $my ? 'LONGTEXT' : 'TEXT';
            $legacy = table_exists($pdo, 'docs') && !has_col($pdo, 'docs', 'business_id');
            $pdo->exec("CREATE TABLE IF NOT EXISTS businesses (id $auto, name VARCHAR(200) NOT NULL, active INT NOT NULL DEFAULT 1, created_at DATETIME NOT NULL)$tail");
            $pdo->exec("CREATE TABLE IF NOT EXISTS users (id $auto, username VARCHAR(100) NOT NULL UNIQUE, pass_hash VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL)$tail");
            foreach (['business_id' => 'INT NOT NULL DEFAULT 1', 'role' => "VARCHAR(10) NOT NULL DEFAULT 'user'", 'active' => 'INT NOT NULL DEFAULT 1', 'last_login' => 'DATETIME NULL'] as $col => $def)
                if (!has_col($pdo, 'users', $col)) $pdo->exec("ALTER TABLE users ADD COLUMN $col $def");
            $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (ip VARCHAR(45) NOT NULL, at DATETIME NOT NULL)$tail");

            $schema = [
                'kv' => ["business_id INT NOT NULL, k VARCHAR(64) NOT NULL, v $text NOT NULL, PRIMARY KEY (business_id, k)", 'k, v'],
                'customers' => ["business_id INT NOT NULL, id VARCHAR(40) NOT NULL, data $text NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (business_id, id)", 'id, data, updated_at'],
                'items' => ["business_id INT NOT NULL, id VARCHAR(40) NOT NULL, data $text NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (business_id, id)", 'id, data, updated_at'],
                'docs' => ["seq $auto, business_id INT NOT NULL, id VARCHAR(40) NOT NULL UNIQUE, type VARCHAR(20) NOT NULL, number INT NOT NULL,
                    doc_date DATE NOT NULL, created_at DATETIME NOT NULL, payload $text NOT NULL, hash CHAR(64) NOT NULL, prev_hash CHAR(64) NOT NULL,
                    print_count INT NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'issued', pdf_file VARCHAR(255) NULL, pdf_sha256 CHAR(64) NULL,
                    UNIQUE (business_id, type, number)",
                    'seq, id, type, number, doc_date, created_at, payload, hash, prev_hash, print_count, status, pdf_file, pdf_sha256'],
                'audit' => ["id $auto, business_id INT NOT NULL, at DATETIME NOT NULL, kind VARCHAR(20) NOT NULL, doc_id VARCHAR(40) NOT NULL DEFAULT '', info TEXT, ip VARCHAR(45)",
                    'id, at, kind, doc_id, info, ip'],
            ];
            foreach ($schema as $t => [$cols, $copy]) {
                if (!table_exists($pdo, $t)) { $pdo->exec("CREATE TABLE $t ($cols)$tail"); continue; }
                if (has_col($pdo, $t, 'business_id')) continue;
                // טבלה מהגרסה הקודמת: בונים מחדש עם עמודת העסק. הנתונים שייכים לעסק 1, והמקור נשמר כגיבוי
                $pdo->exec("DROP TABLE IF EXISTS {$t}_v2");
                $pdo->exec("CREATE TABLE {$t}_v2 ($cols)$tail");
                $pdo->exec("INSERT INTO {$t}_v2 (business_id, $copy) SELECT 1, $copy FROM $t");
                $pdo->exec($my ? "RENAME TABLE $t TO {$t}_v1bak, {$t}_v2 TO $t" : "ALTER TABLE $t RENAME TO {$t}_v1bak");
                if (!$my) $pdo->exec("ALTER TABLE {$t}_v2 RENAME TO $t");
            }
            try { $pdo->exec('CREATE INDEX audit_biz ON audit (business_id, id)'); } catch (PDOException $e) {} // כבר קיים
            if ($legacy || (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
                // התקנה קיימת: העסק הקיים הוא עסק 1, והמשתמשים הקיימים הם מנהלי המערכת
                if (!(int)$pdo->query('SELECT COUNT(*) FROM businesses WHERE id = 1')->fetchColumn()) {
                    $st = $pdo->query("SELECT v FROM kv WHERE business_id = 1 AND k = 'settings'");
                    $name = (json_decode((string)$st->fetchColumn(), true) ?: [])['bizName'] ?? '';
                    $pdo->prepare('INSERT INTO businesses (id, name, active, created_at) VALUES (1, ?, 1, ?)')->execute([$name ?: 'העסק הראשי', now()]);
                }
                $pdo->exec("UPDATE users SET role = 'admin', business_id = 1");
            }
            $sql = $my ? "INSERT INTO meta (k, v) VALUES ('schema', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)"
                       : "INSERT INTO meta (k, v) VALUES ('schema', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v";
            $pdo->prepare($sql)->execute([(string)SCHEMA_VERSION]);
        }
        if (!$my) $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        if (!$my) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $x) {} }
        throw $e;
    } finally {
        if ($my) $pdo->query("SELECT RELEASE_LOCK('pay_migrate')")->fetchColumn();
    }
}

function table_exists(PDO $pdo, string $t): bool {
    if (is_mysql()) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $st->execute([$t]);
        return (int)$st->fetchColumn() > 0;
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
    $st->execute([$t]);
    return (int)$st->fetchColumn() > 0;
}
function has_col(PDO $pdo, string $t, string $col): bool {
    if (is_mysql()) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $st->execute([$t, $col]);
        return (int)$st->fetchColumn() > 0;
    }
    foreach ($pdo->query("PRAGMA table_info($t)")->fetchAll() as $c) if ($c['name'] === $col) return true;
    return false;
}

/* העסק של המשתמש המחובר. כל קריאה וכתיבה של נתונים מוגבלת אליו */
function bid(): int {
    $b = (int)($GLOBALS['PAY_BID'] ?? 0);
    if ($b < 1) throw new ApiError('נדרשת התחברות', 401);
    return $b;
}
function set_bid(int $b): void { $GLOBALS['PAY_BID'] = $b; }

/* ---------- עזרים ---------- */
function now(): string { return gmdate('Y-m-d H:i:s'); }
function now_iso(): string { return gmdate('Y-m-d\TH:i:s.v\Z'); }
function r2($n): float { return round((float)$n + 0.0, 2); }
function num($v): float { return is_numeric(str_replace(',', '', (string)$v)) ? (float)str_replace(',', '', (string)$v) : 0.0; }
function str($v, int $max = 500): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function uid(): string { return base_convert((string)(int)(microtime(true) * 1000), 10, 36) . bin2hex(random_bytes(4)); }
function client_ip(): string { return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45); }

function kv_get(string $k, $default = null) {
    $st = db()->prepare('SELECT v FROM kv WHERE business_id = ? AND k = ?');
    $st->execute([bid(), $k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : json_decode($v, true);
}
function kv_set(string $k, $v): void {
    $j = json_encode($v, JSON_UNESCAPED_UNICODE);
    $sql = is_mysql() ? 'INSERT INTO kv (business_id, k, v) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)'
                      : 'INSERT INTO kv (business_id, k, v) VALUES (?, ?, ?) ON CONFLICT(business_id, k) DO UPDATE SET v = excluded.v';
    db()->prepare($sql)->execute([bid(), $k, $j]);
}

function audit(string $kind, string $docId = '', string $info = ''): void {
    db()->prepare('INSERT INTO audit (business_id, at, kind, doc_id, info, ip) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([bid(), now(), $kind, $docId, mb_substr($info, 0, 1000), client_ip()]);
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

/* המשתמש המחובר, כפי שהוא במסד הנתונים כרגע. משתמש או עסק שהושבתו מנותקים מיד */
function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    if (!logged_in()) return null;
    $st = db()->prepare('SELECT u.id, u.username, u.business_id, u.role, u.active, u.pass_hash, b.active AS biz_active, b.name AS biz_name
        FROM users u JOIN businesses b ON b.id = u.business_id WHERE u.id = ?');
    $st->execute([$_SESSION['uid']]);
    $r = $st->fetch();
    // משתמש שהושבת, עסק שהושבת או סיסמה שהוחלפה: החיבור מתנתק
    if (!$r || !(int)$r['active'] || !(int)$r['biz_active'] || !hash_equals(pass_version($r['pass_hash']), (string)($_SESSION['pv'] ?? ''))) { $_SESSION = []; return null; }
    unset($r['pass_hash']);
    set_bid((int)$r['business_id']);
    return $u = $r;
}
function pass_version(string $hash): string { return substr(hash_hmac('sha256', $hash, (string)cfg('secret')), 0, 16); }
function is_admin(): bool { return (current_user()['role'] ?? '') === 'admin'; }

function require_login(): void {
    if (!current_user()) throw new ApiError('נדרשת התחברות', 401);
    // הגנת CSRF: בקשות שמשנות נתונים חייבות לכלול כותרת מותאמת שדפדפן לא שולח מאתר זר
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && ($_SERVER['HTTP_X_PAY'] ?? '') !== '1') throw new ApiError('בקשה לא מורשית', 403);
}
function require_admin(): void {
    require_login();
    if (!is_admin()) throw new ApiError('הפעולה מותרת למנהל המערכת בלבד', 403);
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

/* תיקיית האחסון של העסק. עסק 1 משתמש בתיקייה הראשית, כמו לפני המעבר לכמה עסקים */
function storage_dir(string $sub = ''): string {
    $b = bid();
    $dir = rtrim((string)(cfg('storage') ?: __DIR__ . '/storage'), '/') . ($b === 1 ? '' : '/b' . $b) . ($sub ? '/' . $sub : '');
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new ApiError('לא ניתן ליצור את תיקיית האחסון');
    return $dir;
}

function fmt_date(string $iso): string {
    $p = explode('-', $iso);
    return count($p) === 3 ? "$p[2]/$p[1]/$p[0]" : $iso;
}
function money(float $n): string { return '₪' . number_format(r2($n), 2); }
