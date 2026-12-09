<?php
/*
 * שידור קובץ במבנה אחיד לרשות המסים (תוספת 1 להוראות, תיאור ה-API מהדורה 3.2026):
 *   1. GetUrlsForUploadingFiles מחזיר שני קישורים: INI ואחריו BKM.
 *   2. לכל קובץ: POST ריק ל-signUrl עם הכותרות שהתקבלו, ומהתשובה (201) כתובת ההעלאה בכותרת Location.
 *   3. PUT של הקובץ לכתובת ההעלאה, בחלקים לפי טבלת הגדלים (308 על כל חלק שהתקבל).
 * אחר כך get-file-status מחזיר לכל קובץ: Uploaded, Approved או Rejected.
 *
 * בסביבת הניסוי (sandbox) הרשות מקבלת רק PDF עד 1MB, לכן שם נשלח PDF קטן לבדיקה במקום הקבצים.
 * הכתובות נקבעות לפי ita.environment, ואפשר לדרוס אותן ב-config.php תחת ita.urls.
 */
declare(strict_types=1);

function uni_urls(): array {
    $c = cfg('ita') ?? [];
    $prod = ($c['environment'] ?? 'sandbox') === 'production';
    return array_merge([
        'uni_links'  => $prod ? 'https://openapi.taxes.gov.il/shaam/production/UniStructFileUploadLinksApi/v1/UploadingFile/GetUrlsForUploadingFiles'
                              : 'https://ita-api.taxes.gov.il/shaam/tsandbox/UniStructFileUploadLinksApi/v1/UploadingFile/GetUrlsForUploadingFiles',
        'uni_status' => $prod ? 'https://ita-api.taxes.gov.il/shaam/production/FilesStatusApi/v1/Files/get-file-status'
                              : 'https://ita-api.taxes.gov.il/shaam/tsandbox/FilesStatusApi/v1/Files/get-file-status',
    ], $c['urls'] ?? []);
}
const UNI_NO_REQ = 'אין דרישה פתוחה מרשות המסים לקובץ במבנה אחיד לתיק ולתקופה האלה. ההפקה נשמרה ולא שודרה.';
class UniNoRequirement extends ApiError {}

function uni_sandbox(): bool { return ((cfg('ita') ?? [])['environment'] ?? 'sandbox') !== 'production'; }

/* בקשת HTTP כללית: מחזירה קוד, גוף וכותרות התשובה */
function http_call(string $method, string $url, ?string $body, array $headers, int $timeout = 60): array {
    $ch = curl_init($url);
    $resHeaders = [];
    // curl מוסיף Content-Type של טופס לכל גוף; הכותרת הריקה מבטלת אותו
    if (!preg_grep('/^content-type:/i', $headers)) $headers[] = 'Content-Type:';
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$resHeaders) {
            $p = strpos($line, ':');
            if ($p) $resHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            return strlen($line);
        },
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) throw new ApiError('אין תקשורת עם השרת המרוחק: ' . $err, 502);
    return ['code' => $code, 'body' => (string)$out, 'headers' => $resHeaders];
}

function uni_error(array $res, string $stage): ApiError {
    $j = json_decode($res['body'], true);
    $msg = $j['error']['message'] ?? $j['moreInformation'] ?? $j['httpMessage'] ?? $j['message'] ?? '';
    $known = [401 => 'ההרשאה מרשות המסים אינה בתוקף. יש להתחבר מחדש בהגדרות.', 403 => 'אין הרשאה לשירות. יש לוודא שהשירות מאושר לתוכנה בפורטל המפתחים.',
        406 => 'למשתמש המחובר אין הרשאה לתיק העוסק הזה.'];
    $text = $known[$res['code']] ?? ($msg !== '' ? (is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_UNICODE)) : 'קוד ' . $res['code']);
    return new ApiError("$stage: $text", 502);
}

/* גודל חלק לפי טבלה בסעיף 3.2: עד 32MB בבקשה אחת */
function uni_chunk_size(int $size): int {
    if ($size <= 33554432) return max($size, 1);
    if ($size <= 250 * 1048576) return 33554432;
    if ($size <= 1073741824) return 67108864;
    return 134217728;
}

/* העלאת קובץ אחד: ייזום (POST) ואז שידור (PUT) */
function uni_upload_file(array $f, string $path): void {
    $size = filesize($path);
    $range = (string)($f['headers']['x-goog-content-length-range'] ?? '');
    if (preg_match('/^\d+,(\d+)$/', $range, $m) && $size > (int)$m[1]) {
        throw new ApiError('הקובץ גדול מהגודל המותר לפי נתוני העסק ברשות המסים (' . number_format((int)$m[1]) . ' בתים). אפשר לפנות ל-APISUPPORT@taxes.gov.il לטיפול פרטני.');
    }
    $h = ['Content-Length: 0'];
    foreach (($f['headers'] ?? []) as $k => $v) $h[] = $k . ': ' . $v;
    $res = http_call('POST', (string)$f['signUrl'], '', $h);
    $loc = $res['headers']['location'] ?? '';
    if ($res['code'] !== 201 || $loc === '') throw uni_error($res, 'ייזום השידור נכשל');

    $chunk = uni_chunk_size($size);
    $fh = fopen($path, 'rb');
    try {
        for ($off = 0; $off < $size || ($size === 0 && $off === 0); $off += $chunk) {
            $data = $size ? fread($fh, min($chunk, $size - $off)) : '';
            $end = $off + strlen($data) - 1;
            $hh = ['Content-Length: ' . strlen($data)];
            if ($chunk < $size) $hh[] = 'Content-Range: bytes ' . $off . '-' . $end . '/' . $size;
            $res = http_call('PUT', $loc, $data, $hh, 300);
            $last = $end + 1 >= $size;
            if ($res['code'] === 400) throw new ApiError('הקובץ נדחה בשידור: גודל הקובץ חורג מהמותר לעסק.', 502);
            if ($last ? !in_array($res['code'], [200, 201], true) : $res['code'] !== 308) throw uni_error($res, 'שידור הקובץ נכשל');
            if ($size === 0) break;
        }
    } finally { fclose($fh); }
}

/* PDF מינימלי לסביבת הניסוי */
function uni_test_pdf(string $title): string {
    $text = preg_replace('/[^A-Za-z0-9 .:_\-]/', '', $title);
    $stream = "BT /F1 14 Tf 60 760 Td ($text) Tj ET";
    $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
    $pdf = "%PDF-1.4\n";
    $xref = [];
    foreach ($objs as $i => $o) { $xref[] = strlen($pdf); $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n"; }
    $at = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($xref as $x) $pdf .= sprintf("%010d 00000 n \n", $x);
    return $pdf . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$at\n%%EOF\n";
}

function of_run_update(string $id, callable $fn): array {
    $runs = kv_get('openformat_runs', []);
    foreach ($runs as $i => $r) if ($r['id'] === $id) {
        $runs[$i] = $fn($r);
        kv_set('openformat_runs', $runs);
        return $runs[$i];
    }
    throw new ApiError('ההפקה לא נמצאה', 404);
}
function of_run_find(string $id): array {
    foreach (kv_get('openformat_runs', []) as $r) if ($r['id'] === $id) return $r;
    throw new ApiError('ההפקה לא נמצאה', 404);
}

/* שידור הפקה קיימת. הקבצים נלקחים מהתיקייה שנשמרה בהפקה, כך שמשודר בדיוק מה שהופק */
function bkmv_send(string $id): array {
    $run = of_run_find($id);
    if (!ita_ready()) throw new ApiError('כדי לשדר יש להתחבר לרשות המסים במסך ההגדרות');
    if (($run['send']['state'] ?? '') === 'sent') throw new ApiError('ההפקה כבר שודרה. לשידור נוסף יש להפיק קבצים מחדש.');
    $dir = storage_dir('openformat/' . str_replace('\\', '/', $run['path']));
    $tmp = [];
    try {
        if (uni_sandbox()) {
            foreach (['INI', 'BKMVDATA'] as $k) { $t = tempnam(sys_get_temp_dir(), 'uni'); file_put_contents($t, uni_test_pdf("ProInvoice sandbox test $k {$run['stamp']}")); $tmp[] = $t; }
        } else {
            $z = new ZipArchive();
            if ($z->open($dir . '/BKMVDATA.zip') !== true) throw new ApiError('קובץ ההפקה לא נמצא בשרת');
            $t = tempnam(sys_get_temp_dir(), 'uni');
            copy($dir . '/INI.TXT', $t); $tmp[] = $t;
            $t = tempnam(sys_get_temp_dir(), 'uni');
            $src = $z->getStream('BKMVDATA.TXT');
            if (!$src) throw new ApiError('הקובץ BKMVDATA.TXT חסר בארכיון');
            $dst = fopen($t, 'wb'); stream_copy_to_stream($src, $dst); fclose($dst); fclose($src); $z->close();
            $tmp[] = $t;
        }
        $body = ['caseNumber' => (int)$run['vat'], 'startPeriod' => $run['from'], 'endPeriod' => $run['to']];
        $rep = (string)((cfg('ita') ?? [])['representor_id'] ?? '');
        if ($rep !== '') $body['representorCompanyId'] = (int)$rep;
        $res = http_call('POST', uni_urls()['uni_links'], json_encode($body), ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . ita_access_token()]);
        $j = json_decode($res['body'], true) ?: [];
        // אין דרישה פתוחה לתיק ולתקופה: ההפקה נשמרת ולא משודרת
        if (preg_match('/no requirement/i', (string)($j['error']['message'] ?? ''))) throw new UniNoRequirement(UNI_NO_REQ);
        if ($res['code'] !== 200 || empty($j['success']) || count($j['data']['files'] ?? []) < 2) throw uni_error($res, 'קבלת קישורי השידור נכשלה');
        $files = [];
        foreach (['INI', 'BKM'] as $i => $kind) {
            $f = $j['data']['files'][$i];
            uni_upload_file($f, $tmp[$i]);
            $files[] = ['kind' => $kind, 'fileName' => (string)$f['fileName'], 'fileUniqueId' => trim((string)$f['fileUniqueId']), 'status' => 'Uploaded', 'description' => ''];
        }
        $send = ['state' => 'sent', 'at' => now_iso(), 'uniqueId' => (string)($j['data']['uniqueId'] ?? ''), 'files' => $files, 'sandbox' => uni_sandbox()];
        audit('ita', '', 'שידור מבנה אחיד ' . $run['path'] . ' · ' . $send['uniqueId']);
    } catch (UniNoRequirement $e) {
        $send = ['state' => 'none', 'at' => now_iso(), 'error' => $e->getMessage(), 'sandbox' => uni_sandbox()];
        of_run_update($id, function ($r) use ($send) { $r['send'] = $send; return $r; });
        audit('ita', '', 'מבנה אחיד ' . $run['path'] . ': אין דרישה פתוחה, לא שודר');
        throw $e;
    } catch (ApiError $e) {
        $send = ['state' => 'error', 'at' => now_iso(), 'error' => $e->getMessage(), 'sandbox' => uni_sandbox()];
        of_run_update($id, function ($r) use ($send) { $r['send'] = $send; return $r; });
        audit('ita', '', 'שידור מבנה אחיד נכשל: ' . $e->getMessage());
        throw $e;
    } finally {
        foreach ($tmp as $t) @unlink($t);
    }
    return of_run_update($id, function ($r) use ($send) { $r['send'] = $send; return $r; });
}

/* בדיקת סטטוס הקליטה של הקבצים ששודרו */
function bkmv_send_status(string $id): array {
    $run = of_run_find($id);
    if (($run['send']['state'] ?? '') !== 'sent') throw new ApiError('ההפקה עדיין לא שודרה');
    $q = array_map(fn($f) => ['fileName' => $f['fileUniqueId']], $run['send']['files']);
    $res = http_call('POST', uni_urls()['uni_status'], json_encode($q), ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . ita_access_token()]);
    $j = json_decode($res['body'], true);
    if ($res['code'] !== 200 || !is_array($j)) throw uni_error($res, 'בדיקת הסטטוס נכשלה');
    $by = [];
    foreach ($j as $x) if (is_array($x)) $by[trim((string)($x['fileName'] ?? ''))] = $x;
    return of_run_update($id, function ($r) use ($by) {
        foreach ($r['send']['files'] as &$f) {
            $x = $by[$f['fileUniqueId']] ?? null;
            if (!$x) continue;
            $f['status'] = !empty($x['isFound']) ? (string)$x['status'] : 'NotFound';
            $f['description'] = (string)($x['description'] ?? '') ?: (string)($x['errorMessage'] ?? '');
        }
        unset($f);
        $r['send']['checked'] = now_iso();
        return $r;
    });
}
