<?php
/*
 * תעודת חתימה עצמית (חתימה אלקטרונית מאובטחת).
 * המפתח הפרטי נוצר בשרת של העסק ולא יוצא ממנו. הסיסמה של קובץ ה-p12 אקראית ונשמרת מוצפנת.
 * אם הוגדרה ב-config.php תעודה מגורם מאשר, היא קודמת לתעודה העצמית.
 */
declare(strict_types=1);

const SELF_P12 = 'selfsigned.p12';

/* חומר החתימה הפעיל: תעודה מגורם מאשר מ-config.php, או התעודה העצמית */
/* תעודה מ-config.php שייכת לבעל המערכת, ולכן חותמת רק את המסמכים של עסק 1 */
function config_sig_active(): bool { return bid() === 1 && !empty((cfg('signature') ?? [])['enabled']); }

function sig_material(): ?array {
    $sig = cfg('signature') ?? [];
    if (config_sig_active()) {
        $raw = @file_get_contents((string)$sig['p12_file']);
        if ($raw === false) throw new ApiError('קובץ התעודה לחתימה לא נמצא');
        if (!openssl_pkcs12_read($raw, $certs, (string)$sig['password'])) throw new ApiError('לא ניתן לפתוח את תעודת החתימה (סיסמה שגויה?)');
        return ['certs' => $certs, 'name' => (string)($sig['name'] ?? ''), 'reason' => (string)($sig['reason'] ?? 'מקור חשבונאי ממוחשב')];
    }
    $meta = kv_get('selfsign');
    if (!$meta) return null;
    $raw = @file_get_contents(storage_dir() . '/' . SELF_P12);
    $pass = open_secret((string)$meta['password']);
    if ($raw === false || $pass === null || !openssl_pkcs12_read($raw, $certs, $pass)) throw new ApiError('לא ניתן לפתוח את תעודת החתימה העצמית');
    return ['certs' => $certs, 'name' => (string)$meta['name'], 'reason' => 'מקור חשבונאי ממוחשב'];
}

function sig_status(): array {
    if (config_sig_active()) return ['active' => true, 'source' => 'config'];
    $m = kv_get('selfsign');
    if (!$m) return ['active' => false, 'source' => ''];
    return ['active' => true, 'source' => 'self', 'name' => $m['name'], 'taxId' => $m['taxId'], 'fingerprint' => $m['fingerprint'],
        'created' => $m['created'], 'notAfter' => $m['notAfter']];
}

function cert_create(array $in): array {
    // אישור בסיסמת המשתמש: פעולה רגישה
    $st = db()->prepare('SELECT pass_hash FROM users WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    if (!password_verify((string)($in['password'] ?? ''), (string)$st->fetchColumn())) throw new ApiError('הסיסמה שגויה', 401);

    $s = settings();
    if (!trim($s['bizName']) || !trim($s['taxId'])) throw new ApiError('יש למלא קודם את שם העסק ומספר העוסק בהגדרות');
    $replace = !empty($in['replace']);
    $dir = storage_dir();
    $file = $dir . '/' . SELF_P12;
    if (kv_get('selfsign') && !$replace) throw new ApiError('כבר קיימת תעודה. אפשר להחליף אותה.', 409);

    $key = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$key) throw new ApiError('יצירת המפתח נכשלה: ' . (openssl_error_string() ?: 'OpenSSL אינו זמין'));
    $dn = ['countryName' => 'IL', 'organizationName' => mb_substr($s['bizName'], 0, 60), 'commonName' => mb_substr($s['bizName'], 0, 60),
        'serialNumber' => preg_replace('/\D/', '', $s['taxId'])];
    if (filter_var($s['email'], FILTER_VALIDATE_EMAIL)) $dn['emailAddress'] = $s['email'];
    $csr = openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'string_mask' => 'utf8only']);
    if (!$csr) throw new ApiError('יצירת בקשת התעודה נכשלה: ' . openssl_error_string());
    $days = 3653; // עשר שנים: מכסה את תקופת השמירה של 7 שנים מתום שנת המס
    $cert = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
    if (!$cert) throw new ApiError('חתימת התעודה נכשלה: ' . openssl_error_string());

    $pass = bin2hex(random_bytes(24));
    if (!openssl_pkcs12_export($cert, $p12, $key, $pass, ['friendly_name' => $s['bizName']])) throw new ApiError('שמירת התעודה נכשלה');
    if (is_file($file)) {
        // התעודה הקודמת נשמרת: היא נדרשת כדי להראות שמסמכים ישנים נחתמו בה
        $old = kv_get('selfsign');
        @chmod($file, 0640);
        rename($file, $dir . '/selfsigned-' . gmdate('Ymd-His') . '-' . preg_replace('/[^A-F0-9]/', '', substr((string)($old['fingerprint'] ?? 'old'), 0, 11)) . '.p12');
        $history = kv_get('selfsign_history', []);
        if ($old) { unset($old['password']); $history[] = $old + ['replaced' => now_iso()]; kv_set('selfsign_history', $history); }
    }
    if (file_put_contents($file, $p12, LOCK_EX) === false) throw new ApiError('לא ניתן לכתוב לתיקיית האחסון');
    @chmod($file, 0440);
    openssl_x509_export($cert, $pem);
    $info = openssl_x509_parse($cert);
    $meta = [
        'password' => seal_secret($pass), 'name' => $s['bizName'], 'taxId' => $s['taxId'],
        'fingerprint' => strtoupper(implode(':', str_split(openssl_x509_fingerprint($cert, 'sha256'), 2))),
        'created' => now_iso(), 'notAfter' => gmdate('Y-m-d', (int)$info['validTo_time_t']), 'pem' => $pem,
    ];
    kv_set('selfsign', $meta);
    audit('cert', '', ($replace ? 'החלפת' : 'יצירת') . ' תעודת חתימה · ' . substr($meta['fingerprint'], 0, 23));
    return sig_status();
}

/* התעודה הציבורית בלבד (ללא המפתח הפרטי), למסירה ללקוחות או לרואה החשבון */
function cert_download(): void {
    $m = kv_get('selfsign');
    if (!$m) throw new ApiError('אין תעודה עצמית', 404);
    header('Content-Type: application/x-x509-ca-cert');
    header('Content-Disposition: attachment; filename="signing-certificate.cer"');
    echo $m['pem'];
}
