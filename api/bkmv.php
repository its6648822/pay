<?php
/*
 * ייצוא בקובץ במבנה אחיד (הוראה 36, גרסה 1.31): INI.TXT ו-BKMVDATA.TXT בתוך קובץ ZIP.
 * רשומות: A100 (פתיחה), C100 (כותרת מסמך), D110 (שורות מסמך), D120 (פרטי תקבולים), Z900 (סגירה).
 * לפני הגשה לרישום התוכנה יש להריץ את הקבצים בסימולטור המבנה האחיד של רשות המסים.
 */
declare(strict_types=1);

const OF_CONST = '&OF1.31&';
const PAY_CODES = ['cash' => 1, 'check' => 2, 'credit' => 3, 'transfer' => 4, 'app' => 9, 'other' => 9];

/* שדה טקסט: מקודד ל-ISO-8859-8 ומרופד ברווחים לאורך המדויק בבתים */
function fx($s, int $len): string {
    $b = mb_convert_encoding(preg_replace('/[\r\n\t]+/', ' ', (string)$s), 'ISO-8859-8', 'UTF-8');
    return str_pad(substr($b, 0, $len), $len, ' ', STR_PAD_RIGHT);
}
/* שדה מספרי ללא סימן, מרופד באפסים */
function fn9($n, int $len): string { return str_pad(substr(preg_replace('/\D/', '', (string)$n), -$len), $len, '0', STR_PAD_LEFT); }
/* סכום עם סימן ומספר ספרות עשרוניות משתמעות */
function fa($v, int $len, int $dec = 2): string {
    $v = (float)$v;
    return ($v < 0 ? '-' : '+') . str_pad((string)(int)round(abs($v) * 10 ** $dec), $len - 1, '0', STR_PAD_LEFT);
}
function fd(string $iso): string { return str_replace('-', '', $iso) ?: '00000000'; }

function bkmv_build(string $from, string $to): array {
    $s = settings();
    $vat = fn9($s['taxId'], 9);
    $primary = fn9((string)random_int(100000000, 999999999) . (string)random_int(100000, 999999), 15);
    $st = db()->prepare("SELECT * FROM docs WHERE business_id = ? AND type <> 'quote' AND doc_date BETWEEN ? AND ? ORDER BY seq");
    $st->execute([bid(), $from, $to]);
    $rows = $st->fetchAll();

    $lines = [];
    $count = ['A100' => 0, 'C100' => 0, 'D110' => 0, 'D120' => 0, 'Z900' => 0];
    $rec = 0;
    $add = function (string $code, string $line) use (&$lines, &$count, &$rec) { $lines[] = $line; $count[$code]++; };

    $rec++;
    $add('A100', 'A100' . fn9($rec, 9) . $vat . $primary . OF_CONST . fx('', 50));

    foreach ($rows as $r) {
        $d = json_decode($r['payload'], true);
        $t = TYPES[$d['type']];
        $tot = $d['totals'];
        $c = $d['customer'];
        $code = fn9($t['code'], 3);
        $num = fx($d['number'], 20);
        $time = gmdate('Hi', strtotime($d['createdAt']));
        $rec++;
        $headerRec = $rec;
        $add('C100', 'C100' . fn9($rec, 9) . $vat . $code . $num . fd($d['date']) . $time
            . fx($c['name'], 50) . fx($c['address'], 50) . fx('', 10) . fx('', 30) . fx('', 8) . fx('', 30) . fx('IL', 2) . fx($c['phone'], 15)
            . fn9($c['kind'] === 'private' ? '' : $c['taxId'], 9) . fd($d['due'] ?: $d['date'])
            . fa(0, 15) . fx('ILS', 3)
            . fa($tot['net'] + ($t['lines'] ? $tot['discount'] : 0), 15) . fa($t['lines'] ? $tot['discount'] : 0, 15) . fa($tot['net'], 15)
            . fa($tot['vat'], 15) . fa($tot['total'], 15) . fa($tot['withholding'], 12)
            . fx('', 15) . fx('', 10) . fx($r['status'] === 'cancelled' ? '1' : '', 1) . fd($d['date']) . fx('', 7) . fx('', 9) . fn9('', 7) . fx('', 13));

        $ref = !empty($d['refId']) ? find_doc($d['refId']) : null;
        foreach ($d['lines'] as $i => $l) {
            $rec++;
            $add('D110', 'D110' . fn9($rec, 9) . $vat . $code . $num . fn9($i + 1, 4)
                . fn9($ref ? TYPES[$ref['type']]['code'] : '', 3) . fx($ref ? $ref['number'] : '', 20) . fx('2', 1)
                . fx('', 20) . fx($l['desc'], 30) . fx('', 50) . fx('', 30) . fx('יחידה', 20)
                . fa($l['qty'], 17, 4) . fa($l['price'], 15) . fa(r2($l['qty'] * $l['price']) - ($tot['lines'][$i] ?? 0), 15) . fa($tot['lines'][$i] ?? 0, 15)
                . fn9((int)round($tot['rate'] * 100), 4) . fx('', 7) . fd($d['date']) . fn9($headerRec, 7) . fx('', 7) . fx('', 21));
        }
        foreach ($d['payments'] as $i => $p) {
            $rec++;
            $add('D120', 'D120' . fn9($rec, 9) . $vat . $code . $num . fn9($i + 1, 4) . fn9(PAY_CODES[$p['method']] ?? 9, 1)
                . fn9($p['bank'] ?? '', 10) . fn9($p['branch'] ?? '', 10) . fx($p['account'] ?? '', 15) . fn9($p['checkNo'] ?? '', 10)
                . fd($p['date']) . fa($p['amount'], 15) . fn9('', 1) . fx($p['cardType'] ?? '', 20)
                . fn9($p['method'] === 'credit' ? ((int)($p['installments'] ?? 1) > 1 ? 3 : 1) : '', 1)
                . fx('', 7) . fd($d['date']) . fn9($headerRec, 7) . fx('', 60));
        }
    }
    $rec++;
    $add('Z900', 'Z900' . fn9($rec, 9) . $vat . $primary . OF_CONST . fn9($rec, 15) . fx('', 50));

    $sw = cfg('software') ?? [];
    $year = substr($from, 0, 4);
    $ini = 'A000' . fx('', 5) . fn9($rec, 15) . $vat . $primary . OF_CONST
        . fn9((cfg('ita')['software_number'] ?? ''), 8) . fx($sw['name'] ?? 'Pay Invoices', 20) . fx($sw['version'] ?? '1.0', 20)
        . fn9($sw['vendor_id'] ?? '', 9) . fx($sw['vendor'] ?? '', 20) . '2' . fx('OPENFRMT', 50) . '0' . '0'
        . fn9($s['bizType'] === 'company' ? $s['taxId'] : '', 9) . fn9('', 9) . fx('', 10)
        . fx($s['bizName'], 50) . fx($s['address'], 50) . fx('', 10) . fx('', 30) . fx('', 8)
        . fn9($year, 4) . fd($from) . fd($to) . gmdate('Ymd') . gmdate('Hi') . '0' . '1' . fx('ZIP', 20) . fx('ILS', 3) . '0' . fx('', 46);
    $iniLines = [$ini];
    foreach ($count as $code => $n) if ($n) $iniLines[] = $code . fn9($n, 15);

    return ['ini' => implode("\r\n", $iniLines) . "\r\n", 'data' => implode("\r\n", $lines) . "\r\n", 'vat' => $vat, 'count' => $count];
}

function bkmv_download(string $from, string $to): void {
    if (!$from || !$to || $from > $to) throw new ApiError('יש לבחור טווח תאריכים תקין');
    $b = bkmv_build($from, $to);
    $dir = 'OPENFRMT/' . substr($b['vat'], 0, 8) . '.' . substr($from, 2, 2) . '/' . gmdate('mdHi');
    $tmp = tempnam(sys_get_temp_dir(), 'bkmv');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new ApiError('יצירת קובץ ZIP נכשלה');
    $zip->addFromString($dir . '/INI.TXT', $b['ini']);
    $zip->addFromString($dir . '/BKMVDATA.TXT', $b['data']);
    $zip->close();
    audit('bkmv', '', "מבנה אחיד $from עד $to");
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="OPENFRMT-' . $from . '-' . $to . '.zip"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
}
