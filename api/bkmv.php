<?php
/*
 * ממשק פתוח: הפקת קבצים במבנה אחיד לפי "הוראות להפקת קבצים במבנה אחיד" גרסה 1.31 (הוראה 36).
 * הפלט: INI.TXT, וארכיב BKMVDATA.zip שבו BKMVDATA.TXT, בנתיב OPENFRMT/<8 ספרות עוסק>.<שנת הפקה>/<MMDDhhmm>.
 * רשומות: A100 פתיחה, C100 כותרת מסמך, D110 שורות מסמך, D120 פרטי תקבולים, Z900 סגירה.
 * התוכנה אינה מנהלת הנהלת חשבונות או מלאי, ולכן אין רשומות B100, B110, M100 (שדה 1013 = 0).
 * בכל הפקה נשמרים הקבצים וסיכום ההפקה (דוח לפי נספח 4, סעיף 5.4).
 */
declare(strict_types=1);

const OF_CONST = '&OF1.31&';
const PAY_CODES = ['cash' => 1, 'check' => 2, 'credit' => 3, 'transfer' => 4, 'app' => 9, 'other' => 9];

/* נספח 1: טבלת סוגי מסמכים. הדוח לאימות נתונים (סעיף 2.6) מציג את כולם, עם אפס למסמכים שהתוכנה לא מנהלת */
const OF_DOC_TYPES = [
    100 => 'הזמנה', 200 => 'תעודת משלוח', 205 => 'תעודת משלוח סוכן', 210 => 'תעודת החזרה', 300 => 'חשבונית / חשבונית עסקה',
    305 => 'חשבונית מס', 310 => 'חשבונית ריכוז', 320 => 'חשבונית מס / קבלה', 330 => 'חשבונית מס זיכוי', 340 => 'חשבונית שריון',
    345 => 'חשבונית סוכן', 400 => 'קבלה', 405 => 'קבלה על תרומות', 410 => 'יציאה מקופה', 420 => 'הפקדת בנק', 500 => 'הזמנת רכש',
    600 => 'תעודת משלוח רכש', 610 => 'החזרת רכש', 700 => 'חשבונית מס רכש', 710 => 'זיכוי רכש', 800 => 'יתרת פתיחה',
    810 => 'כניסה כללית למלאי', 820 => 'יציאה כללית מהמלאי', 830 => 'העברה בין מחסנים', 840 => 'עדכון בעקבות ספירה',
    900 => 'דוח ייצור - כניסה', 910 => 'דוח ייצור - יציאה',
];
const OF_RECORDS = ['A100' => 'רשומת פתיחה', 'B100' => 'תנועות בהנהלת חשבונות', 'B110' => 'חשבון בהנהלת חשבונות', 'C100' => 'כותרת מסמך',
    'D110' => 'פרטי מסמך', 'D120' => 'פרטי קבלות', 'M100' => 'פריטים במלאי', 'Z900' => 'רשומת סיום'];

/* שדה אלפאנומרי: מקודד ל-ISO-8859-8 ומרופד ברווחים משמאל לימין לאורך המדויק בבתים */
function fx($s, int $len): string {
    $b = mb_convert_encoding(preg_replace('/[\r\n\t]+/', ' ', (string)$s), 'ISO-8859-8', 'UTF-8');
    return str_pad(substr($b, 0, $len), $len, ' ', STR_PAD_RIGHT);
}
/* שדה נומרי: ספרות בלבד, אפסים מובילים */
function fn9($n, int $len): string { return str_pad(substr(preg_replace('/\D/', '', (string)$n), -$len), $len, '0', STR_PAD_LEFT); }
/* סכום עם סימן וספרות עשרוניות משתמעות, למשל x9(12)v99 */
function fa($v, int $len, int $dec = 2): string {
    $v = round((float)$v, $dec);
    return ($v < 0 ? '-' : '+') . str_pad((string)(int)round(abs($v) * 10 ** $dec), $len - 1, '0', STR_PAD_LEFT);
}
function fd(string $iso): string { return preg_match('/^\d{4}-\d{2}-\d{2}/', $iso) ? str_replace('-', '', substr($iso, 0, 10)) : '00000000'; }

/* זמן ישראל */
function il_time(string $iso = 'now'): DateTimeImmutable {
    return (new DateTimeImmutable($iso, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Jerusalem'));
}

/* מפתח לקוח קבוע (שדה 1225): מזהה הלקוח בכרטסת, ואם אין, מזהה שנגזר מהשם ומהמספר */
function of_customer_keys(): array {
    $st = db()->prepare('SELECT id, data FROM customers WHERE business_id = ?');
    $st->execute([bid()]);
    $map = [];
    foreach ($st->fetchAll() as $r) {
        $c = json_decode($r['data'], true) ?: [];
        $map[mb_strtolower(trim((string)($c['name'] ?? ''))) . '|' . preg_replace('/\D/', '', (string)($c['taxId'] ?? ''))] = $r['id'];
    }
    return $map;
}
function of_customer_key(array $c, array $map): string {
    $k = mb_strtolower(trim((string)$c['name'])) . '|' . preg_replace('/\D/', '', (string)($c['taxId'] ?? ''));
    return substr($map[$k] ?? ('C' . substr(hash('sha256', $k), 0, 14)), 0, 15);
}

/* סכומי הכותרת לפי המפרט: לפני מע"מ, הנחה בסימן מינוס, ובקבלה סכום ללא הניכוי במקור (הבהרה 4) */
function of_amounts(array $d): array {
    $t = TYPES[$d['type']];
    $tot = $d['totals'];
    if (!$t['lines']) {
        $paid = r2($tot['paid']);
        return ['before' => $paid, 'disc' => 0.0, 'net' => $paid, 'vat' => 0.0, 'total' => $paid, 'wh' => r2($tot['withholding']), 'f' => 1.0];
    }
    $rate = (float)$tot['rate'];
    $f = (!empty($d['inclVat']) && $rate) ? 1 / (1 + $rate / 100) : 1.0; // מחירים שהוזנו כולל מע"מ
    $before = r2($tot['gross'] * $f);
    return ['before' => $before, 'disc' => r2($before - $tot['net']), 'net' => r2($tot['net']), 'vat' => r2($tot['vat']),
        'total' => r2($tot['total']), 'wh' => r2($tot['withholding']), 'f' => $f];
}

function of_docs(string $from, string $to): array {
    $st = db()->prepare("SELECT * FROM docs WHERE business_id = ? AND type <> 'quote' AND doc_date BETWEEN ? AND ? ORDER BY seq");
    $st->execute([bid(), $from, $to]);
    return $st->fetchAll();
}

/* כרטיסי לקוח לרשומות B110: יתרה לפני התקופה, חובה וזכות בתקופה.
   חובה: חשבונית מס וחשבונית מס/קבלה. זכות: קבלה, זיכוי ותשלום בחשבונית מס/קבלה (כולל ניכוי במקור) */
function of_ledger(string $from, string $to, array $keys): array {
    $st = db()->prepare("SELECT payload, doc_date FROM docs WHERE business_id = ? AND type IN ('tax', 'taxreceipt', 'credit', 'receipt') AND status <> 'cancelled' AND doc_date <= ? ORDER BY seq");
    $st->execute([bid(), $to]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $d = json_decode($r['payload'], true);
        $tot = $d['totals'];
        $dr = in_array($d['type'], ['tax', 'taxreceipt'], true) ? (float)$tot['total'] : 0.0;
        $cr = $d['type'] === 'credit' ? (float)$tot['total'] : (TYPES[$d['type']]['pay'] ? r2((float)$tot['paid'] + (float)$tot['withholding']) : 0.0);
        $k = of_customer_key($d['customer'], $keys);
        $a = $out[$k] ?? ['customer' => $d['customer'], 'open' => 0.0, 'dr' => 0.0, 'cr' => 0.0];
        if ($r['doc_date'] < $from) $a['open'] = r2($a['open'] + $dr - $cr);
        else { $a['dr'] = r2($a['dr'] + $dr); $a['cr'] = r2($a['cr'] + $cr); }
        $a['customer'] = $d['customer'];
        $out[$k] = $a;
    }
    return $out;
}

function bkmv_build(string $from, string $to, DateTimeImmutable $at): array {
    $s = settings();
    $vat = fn9($s['taxId'], 9);
    $primary = (string)random_int(1, 9) . fn9((string)random_int(0, 9999999) . (string)random_int(0, 9999999), 14);
    $path = 'OPENFRMT\\' . substr($vat, 0, 8) . '.' . $at->format('y') . '\\' . $at->format('mdHi');
    $keys = of_customer_keys();

    $lines = [];
    $count = ['A100' => 0, 'B110' => 0, 'C100' => 0, 'D110' => 0, 'D120' => 0, 'Z900' => 0];
    $rec = 0;
    $add = function (string $code, string $body) use (&$lines, &$count, &$rec) {
        $rec++;
        $lines[] = $code . fn9($rec, 9) . $body;
        $count[$code]++;
    };

    $add('A100', $vat . $primary . OF_CONST . fx('', 50));

    // B110: חשבון לכל לקוח שמופיע במסמכי התקופה (מפתח החשבון = שדה 1225)
    $docs = of_docs($from, $to);
    $ledger = of_ledger($from, $to, $keys);
    $used = [];
    foreach ($docs as $r) $used[of_customer_key(json_decode($r['payload'], true)['customer'], $keys)] = true;
    foreach (array_keys($used) as $k) {
        $a = $ledger[$k] ?? ['customer' => null, 'open' => 0.0, 'dr' => 0.0, 'cr' => 0.0];
        if (!$a['customer']) foreach ($docs as $r) { $c = json_decode($r['payload'], true)['customer']; if (of_customer_key($c, $keys) === $k) { $a['customer'] = $c; break; } }
        $c = $a['customer'];
        $add('B110', $vat . fx($k, 15) . fx($c['name'], 50) . fx('100', 15) . fx('לקוחות', 30)                     // 1402-1406
            . fx($c['address'] ?? '', 50) . fx('', 10) . fx('', 30) . fx('', 8) . fx('', 30) . fx('IL', 2)          // 1407-1412
            . fx('', 15) . fa($a['open'], 15) . fa($a['dr'], 15) . fa($a['cr'], 15)                                 // 1413-1416
            . fn9('', 4) . fn9(($c['kind'] ?? '') === 'private' ? '' : ($c['taxId'] ?? ''), 9) . fx('', 7)          // 1417, 1419, 1421
            . fa(0, 15) . fx('', 3) . fx('', 16));                                                                   // 1422-1424
    }

    $link = 0;
    foreach ($docs as $r) {
        $d = json_decode($r['payload'], true);
        $t = TYPES[$d['type']];
        $c = $d['customer'];
        $a = of_amounts($d);
        $code = fn9($t['code'], 3);
        $num = fx($d['number'], 20);
        $made = il_time((string)$d['createdAt']);
        $link++;
        $add('C100', $vat . $code . $num . $made->format('Ymd') . $made->format('Hi')            // 1202-1206
            . fx($c['name'], 50) . fx($c['address'], 50) . fx('', 10) . fx('', 30) . fx('', 8) . fx('', 30) . fx('IL', 2) // 1207-1213
            . fx($c['phone'], 15) . fn9($c['kind'] === 'private' ? '' : $c['taxId'], 9)                // 1214-1215
            . fd($d['due'] ?: $d['date'])                                                               // 1216 תאריך ערך
            . fx('', 15) . fx('', 3)                                                                    // 1217-1218 מט"ח: רק בחשבונית ייצוא
            . fa($a['before'], 15) . fa(-$a['disc'], 15) . fa($a['net'], 15) . fa($a['vat'], 15)        // 1219-1222
            . fa($a['total'], 15) . fa($a['wh'], 12)                                                    // 1223-1224
            . fx(of_customer_key($c, $keys), 15) . fx('', 10)                                           // 1225-1226
            . fx($r['status'] === 'cancelled' ? '1' : '', 1) . fd($d['date'])                           // 1228, 1230
            . fx('', 7) . fx('', 9) . fn9($link, 7) . fx('', 13));                                      // 1231, 1233, 1234, 1235

        $ref = !empty($d['refId']) ? find_doc($d['refId']) : null;
        $refCode = $ref && TYPES[$ref['type']]['code'] ? TYPES[$ref['type']]['code'] : 0;
        foreach ($d['lines'] as $i => $l) {
            $lineTotal = r2(($d['totals']['lines'][$i] ?? 0) * $a['f']);
            $gross = r2($l['qty'] * $l['price'] * $a['f']);
            $add('D110', $vat . $code . $num . fn9($i + 1, 4)                                           // 1252-1255
                . fn9($refCode ?: '', 3) . fx($refCode ? $ref['number'] : '', 20) . fn9('', 1)          // 1256-1258
                . fx('', 20) . fx($l['desc'], 30) . fx('', 50) . fx('', 30) . fx('יחידה', 20)           // 1259-1263
                . fa($l['qty'], 17, 4) . fa($l['price'] * $a['f'], 15) . fa(-r2($gross - $lineTotal), 15) . fa($lineTotal, 15) // 1264-1267
                . fn9((int)round($d['totals']['rate'] * 100), 4) . fx('', 7) . fd($d['date'])           // 1268, 1270, 1272
                . fn9($link, 7) . fx('', 7) . fx('', 21));                                             // 1273-1275
        }
        foreach ($d['payments'] as $i => $p) {
            $check = $p['method'] === 'check';
            $credit = $p['method'] === 'credit';
            $add('D120', $vat . $code . $num . fn9($i + 1, 4) . fn9(PAY_CODES[$p['method']] ?? 9, 1) // 1302-1306
                . fn9($check ? ($p['bank'] ?? '') : '', 10) . fn9($check ? ($p['branch'] ?? '') : '', 10)  // 1307-1308
                . fn9($check ? ($p['account'] ?? '') : '', 15) . fn9($check ? ($p['checkNo'] ?? '') : '', 10) // 1309-1310
                . fd($p['date']) . fa($p['amount'], 15)                                                 // 1311-1312
                . fn9('', 1) . fx($credit ? ($p['cardType'] ?? '') : '', 20)                            // 1313-1314
                . fn9($credit ? ((int)($p['installments'] ?? 1) > 1 ? 2 : 1) : '', 1)                   // 1315: 1 רגיל, 2 תשלומים
                . fx('', 7) . fd($d['date']) . fn9($link, 7) . fx('', 60));                             // 1320, 1322-1324
        }
    }
    $add('Z900', $vat . $primary . OF_CONST . fn9($rec + 1, 15) . fx('', 50));

    $sw = cfg('software') ?? [];
    $ini = 'A000' . fx('', 5) . fn9($rec, 15) . $vat . $primary . OF_CONST                             // 1000-1005
        . fn9((cfg('ita')['software_number'] ?? ''), 8) . fx($sw['name'] ?? 'ProInvoice', 20) . fx($sw['version'] ?? '1.0', 20) // 1006-1008
        . fn9($sw['vendor_id'] ?? '', 9) . fx($sw['vendor'] ?? '', 20)                                 // 1009-1010
        . '2' . fx($path, 50) . '0' . '0'                                                               // 1011 רב שנתי, 1012, 1013 לא רלוונטי, 1014
        . fn9($s['bizType'] === 'company' ? $s['taxId'] : '', 9) . fn9('', 9) . fx('', 10)             // 1015-1017
        . fx($s['bizName'], 50) . fx($s['address'], 50) . fx('', 10) . fx('', 30) . fx('', 8)          // 1018-1022
        . fn9('', 4) . fd($from) . fd($to) . $at->format('Ymd') . $at->format('Hi')                    // 1023-1027
        . '0' . '1' . fx('zip', 20) . fx('ILS', 3) . '0' . fx('', 46);                                 // 1028-1035
    $iniLines = [$ini];
    foreach ($count as $code => $n) if ($n && $code !== 'A100' && $code !== 'Z900') $iniLines[] = $code . fn9($n, 15);

    return ['ini' => implode("\r\n", $iniLines) . "\r\n", 'data' => implode("\r\n", $lines) . "\r\n",
        'vat' => $vat, 'count' => $count, 'path' => $path, 'primary' => $primary];
}

/* דוח לאימות נתונים (סעיף 2.6 ב'): לכל סוג מסמך בנספח 1, כמות וסך כספי בטווח התאריכים */
function of_doc_summary(string $from, string $to): array {
    $rows = [];
    foreach (OF_DOC_TYPES as $code => $name) $rows[$code] = ['code' => $code, 'name' => $name, 'count' => 0, 'sum' => 0.0, 'managed' => false];
    foreach (TYPES as $t) if ($t['code'] && isset($rows[$t['code']])) $rows[$t['code']]['managed'] = true;
    foreach (of_docs($from, $to) as $r) {
        $d = json_decode($r['payload'], true);
        $code = TYPES[$d['type']]['code'];
        $rows[$code]['count']++;
        $rows[$code]['sum'] = r2($rows[$code]['sum'] + of_amounts($d)['total']);
    }
    return array_values($rows);
}

function of_valid_range(string $from, string $to): void {
    if (!$from || !$to || $from > $to) throw new ApiError('יש לבחור טווח תאריכים תקין');
    if (!preg_match('/^\d{9}$/', fn9(settings()['taxId'], 9)) || !trim(settings()['taxId'])) throw new ApiError('יש למלא מספר עוסק בהגדרות');
}

/* הפקה: שמירת הקבצים בנתיב לפי סעיף 2.2, וארכיב להורדה */
function bkmv_create(string $from, string $to): array {
    of_valid_range($from, $to);
    $runs = kv_get('openformat_runs', []);
    $at = il_time();
    // שתי הפקות באותה דקה: השנייה נרשמת בדקה העוקבת (סעיף 2.2)
    $used = array_column($runs, 'stamp');
    while (in_array($at->format('YmdHi'), $used, true)) $at = $at->modify('+1 minute');
    $b = bkmv_build($from, $to, $at);
    $rel = str_replace('\\', '/', $b['path']);
    $dir = storage_dir('openformat/' . $rel);

    $inner = $dir . '/BKMVDATA.zip';
    $z = new ZipArchive();
    if ($z->open($inner, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new ApiError('יצירת הארכיב נכשלה');
    $z->addFromString('BKMVDATA.TXT', $b['data']);
    $z->close();
    file_put_contents($dir . '/INI.TXT', $b['ini']);

    $outer = $dir . '/OPENFRMT.zip';
    $z = new ZipArchive();
    if ($z->open($outer, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new ApiError('יצירת קובץ ההורדה נכשלה');
    $z->addFromString($rel . '/INI.TXT', $b['ini']);
    $z->addFile($inner, $rel . '/BKMVDATA.zip');
    $z->close();

    $s = settings();
    $sw = cfg('software') ?? [];
    $run = ['id' => uid(), 'stamp' => $at->format('YmdHi'), 'date' => $at->format('d/m/y'), 'time' => $at->format('H:i'),
        'from' => $from, 'to' => $to, 'vat' => $b['vat'], 'bizName' => $s['bizName'], 'path' => $b['path'], 'primary' => $b['primary'],
        'counts' => $b['count'], 'software' => $sw['name'] ?? 'ProInvoice', 'regNumber' => (string)(cfg('ita')['software_number'] ?? ''),
        'docs' => of_doc_summary($from, $to)];
    array_unshift($runs, $run);
    kv_set('openformat_runs', array_slice($runs, 0, 200));
    audit('bkmv', '', "מבנה אחיד $from עד $to · {$b['path']}");
    // שידור מיד עם סיום ההפקה (תוספת 1). כישלון לא מבטל את ההפקה: אפשר לשדר שוב מדוח ההפקה
    if (ita_ready()) {
        try { $run = bkmv_send($run['id']); } catch (ApiError $e) { $run = of_run_find($run['id']); }
    }
    return $run;
}

function bkmv_download(string $id): void {
    foreach (kv_get('openformat_runs', []) as $r) {
        if ($r['id'] !== $id) continue;
        $f = storage_dir('openformat/' . str_replace('\\', '/', $r['path'])) . '/OPENFRMT.zip';
        if (!is_file($f)) throw new ApiError('קובץ ההפקה לא נמצא', 404);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="OPENFRMT-' . substr($r['vat'], 0, 8) . '-' . $r['stamp'] . '.zip"');
        header('Content-Length: ' . filesize($f));
        readfile($f);
        return;
    }
    throw new ApiError('ההפקה לא נמצאה', 404);
}
