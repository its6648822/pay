<?php
/* קובצי PDF: מקור שנשמר בארכיון בעת ההפקה, העתקים לפי דרישה, וחתימה אלקטרונית */
declare(strict_types=1);
require_once __DIR__ . '/vendor/autoload.php';

/* TCPDF מוסיף כברירת מחדל קישור נסתר לאתר הספרייה בתחתית הדף. במסמך חשבונאי הוא מיותר */
class PayPDF extends TCPDF {
    public function __construct(...$args) {
        parent::__construct(...$args);
        $this->tcpdflink = false;
    }
}

const PAY_LABELS = ['cash' => 'מזומן', 'check' => "צ'ק", 'credit' => 'כרטיס אשראי', 'transfer' => 'העברה בנקאית', 'app' => 'אפליקציית תשלום', 'other' => 'אחר'];
const BIZ_ID_LABELS = ['morshe' => 'עוסק מורשה', 'company' => 'ח.פ.', 'patur' => 'עוסק פטור'];

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
/* טקסט משמאל לימין (דוא"ל, אתר) בתוך שורה עברית */
function ltr(string $s): string { return "\u{202A}" . $s . "\u{202C}"; }

function pdf_html(array $doc, string $label): string {
    $t = TYPES[$doc['type']];
    $b = $doc['biz'];
    $c = $doc['customer'];
    $tot = $doc['totals'];
    $patur = ($b['bizType'] ?? '') === 'patur';
    $logo = '';
    if (!empty($b['logoRef'])) {
        $data = (string)kv_get('logo_' . $b['logoRef'], '');
        if (preg_match('#^data:image/(png|jpeg|jpg);base64,(.+)$#', $data, $m)) $logo = '<img src="@' . $m[2] . '" height="48">';
    }
    $due = ['quote' => 'בתוקף עד', 'proforma' => 'לתשלום עד', 'tax' => 'לתשלום עד'][$doc['type']] ?? '';
    $ref = !empty($doc['refId']) ? find_doc($doc['refId']) : null;
    $refText = $ref ? (($doc['type'] === 'credit' ? 'זיכוי ל' : ($doc['type'] === 'receipt' ? 'תשלום עבור ' : 'על בסיס ')) . TYPES[$ref['type']]['name'] . ' ' . $ref['number']) : '';

    $html = '<style>
        td { font-size: 9.5pt; } .muted { color: #555555; } .big { font-size: 17pt; font-weight: bold; }
        .lbl { background-color: #ffd6e0; color: #8a1c3a; font-weight: bold; } th { background-color: #0b0b0b; color: #ffffff; font-size: 9pt; }
        .grand { font-size: 12pt; font-weight: bold; } .box { background-color: #f4f6f5; }
    </style>';
    $html .= '<table cellpadding="2"><tr>
        <td width="60%">' . $logo . '<br><span class="big">' . h($b['bizName']) . '</span><br>'
        . h(BIZ_ID_LABELS[$b['bizType']] ?? '') . ' ' . h($b['taxId']) . '<br>'
        . implode(' · ', array_map(fn($x) => preg_match('/[@.\/:]/u', $x) && !preg_match('/\p{Hebrew}/u', $x) ? ltr(h($x)) : h($x), array_filter([$b['address'], $b['phone'], $b['email'], $b['website'] ?? '']))) . '</td>
        <td width="40%" align="left"><span class="lbl"> ' . h($label) . ' </span><br><span class="big">' . h($t['name']) . '</span><br>
        <b>מס\' ' . (int)$doc['number'] . '</b><br>תאריך: ' . fmt_date($doc['date'])
        . ($due && !empty($doc['due']) ? '<br>' . $due . ': ' . fmt_date($doc['due']) : '') . '</td></tr></table>';
    $html .= '<hr style="height:2px;color:#00a86b;">';
    $html .= '<table cellpadding="2"><tr><td width="60%"><span class="muted">' . ($doc['type'] === 'receipt' ? 'התקבל מאת' : 'לכבוד') . '</span><br><b>' . h($c['name']) . '</b>'
        . ($c['taxId'] !== '' ? '<br>' . ($c['kind'] === 'private' ? 'ת.ז.' : 'ע.מ. / ח.פ.') . ': ' . h($c['taxId']) : '')
        . ($c['address'] !== '' ? '<br>' . h($c['address']) : '') . '</td>
        <td width="40%" align="left">' . (!empty($doc['allocation']) ? 'מספר הקצאה: <b>' . h($doc['allocation']) . '</b><br>' : '') . h($refText) . '</td></tr></table><br>';

    if ($t['lines']) {
        $html .= '<table cellpadding="4" border="0"><tr><th width="5%">#</th><th width="45%">תיאור</th><th width="10%" align="left">כמות</th>
            <th width="15%" align="left">מחיר ליח\'</th><th width="10%" align="left">הנחה</th><th width="15%" align="left">סה"כ</th></tr>';
        foreach ($doc['lines'] as $i => $l) {
            $html .= '<tr><td>' . ($i + 1) . '</td><td>' . h($l['desc']) . '</td><td align="left">' . h($l['qty'] + 0) . '</td><td align="left">' . money($l['price'])
                . '</td><td align="left">' . ($l['disc'] ? h($l['disc'] + 0) . '%' : '') . '</td><td align="left">' . money($tot['lines'][$i] ?? 0) . '</td></tr>';
        }
        $html .= '</table><br>';
        $rows = [];
        if ($tot['discount']) { $rows[] = ['סה"כ לפני הנחה', money($tot['gross'])]; $rows[] = ['הנחה ' . h($doc['discPct'] + 0) . '%', '-' . money($tot['discount'])]; }
        if (!$patur) { $rows[] = ['סה"כ לפני מע"מ', money($tot['net'])]; $rows[] = [$tot['rate'] ? 'מע"מ ' . h($tot['rate'] + 0) . '%' : 'מע"מ', $tot['rate'] ? money($tot['vat']) : 'פטור']; }
        $rows[] = [$doc['type'] === 'credit' ? 'סה"כ לזיכוי' : ($t['pay'] ? 'סה"כ' : 'סה"כ לתשלום'), money($tot['total']), true];
        $html .= pdf_totals($rows);
        if (!empty($doc['vatExempt']) && $doc['exemptReason'] !== '' && !$patur) $html .= '<p class="muted">פטור ממע"מ: ' . h($doc['exemptReason']) . '</p>';
    }
    if ($t['pay']) {
        $html .= '<p><b>פרטי התקבול</b></p><table cellpadding="4"><tr><th width="25%">אמצעי תשלום</th><th width="40%">פרטים</th><th width="15%">תאריך</th><th width="20%" align="left">סכום</th></tr>';
        foreach ($doc['payments'] as $p) {
            $det = array_filter([
                isset($p['bank']) ? 'בנק ' . $p['bank'] : '', isset($p['branch']) ? 'סניף ' . $p['branch'] : '', isset($p['account']) ? 'חשבון ' . $p['account'] : '',
                isset($p['checkNo']) ? "צ'ק " . $p['checkNo'] : '', $p['cardType'] ?? '', isset($p['card4']) ? 'מסתיים ב-' . $p['card4'] : '',
                (int)($p['installments'] ?? 0) > 1 ? $p['installments'] . ' תשלומים' : '', $p['ref'] ?? '',
            ]);
            $html .= '<tr><td>' . h(PAY_LABELS[$p['method']] ?? '') . '</td><td>' . h(implode(' · ', $det)) . '</td><td>' . fmt_date($p['date']) . '</td><td align="left">' . money($p['amount']) . '</td></tr>';
        }
        $html .= '</table><br>';
        $rows = [];
        if ($tot['withholding']) $rows[] = ['ניכוי מס במקור', money($tot['withholding'])];
        $rows[] = ['סה"כ התקבל', money($tot['paid'] + $tot['withholding']), true];
        $html .= pdf_totals($rows);
    }
    if ($doc['notes'] !== '') $html .= '<table cellpadding="6"><tr><td class="box"><b>הערות</b><br>' . nl2br(h($doc['notes'])) . '</td></tr></table><br>';
    if (!empty($b['bank']) && in_array($doc['type'], ['tax', 'proforma', 'quote'], true))
        $html .= '<table cellpadding="6"><tr><td class="box"><b>פרטים לתשלום</b><br>' . nl2br(h($b['bank'])) . '</td></tr></table><br>';
    if ($doc['type'] === 'proforma') $html .= '<p align="center" style="color:#8a1c3a;font-weight:bold;">מסמך זה אינו חשבונית מס</p>';
    if ($doc['type'] === 'quote') $html .= '<p align="center" style="color:#8a1c3a;font-weight:bold;">הצעת מחיר זו אינה מהווה חשבונית</p>';
    if (!empty($b['footer'])) $html .= '<p align="center" class="muted">' . h($b['footer']) . '</p>';
    return $html;
}

function pdf_totals(array $rows): string {
    $o = '<table cellpadding="3"><tr><td width="55%"></td><td width="45%"><table cellpadding="3">';
    foreach ($rows as $r) {
        $cls = !empty($r[2]) ? ' class="grand" style="border-top:1px solid #111111;"' : '';
        $o .= '<tr><td' . $cls . '>' . $r[0] . '</td><td align="left"' . $cls . '>' . $r[1] . '</td></tr>';
    }
    return $o . '</table></td></tr></table><br>';
}

function pdf_build(array $doc, string $label, string $hash): string {
    $pdf = new PayPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $b = $doc['biz'];
    $title = TYPES[$doc['type']]['name'] . ' ' . $doc['number'];
    $pdf->SetCreator('Pay Invoices');
    $pdf->SetAuthor((string)$b['bizName']);
    $pdf->SetTitle($title . ' - ' . $label);
    $pdf->SetSubject($title);
    $pdf->setPrintHeader(false);
    $pdf->setFooterFont(['dejavusans', '', 7]);
    $pdf->setFooterData([0, 0, 0], [255, 255, 255]);
    $pdf->SetMargins(14, 14, 14);
    $pdf->SetFooterMargin(10);
    $pdf->SetAutoPageBreak(true, 22);
    $pdf->setRTL(true);
    $pdf->setLanguageArray(['a_meta_charset' => 'UTF-8', 'a_meta_dir' => 'rtl', 'a_meta_language' => 'he', 'w_page' => 'עמוד']);
    $pdf->SetFont('dejavusans', '', 10);
    $sig = pdf_sign($pdf);
    $pdf->AddPage();
    $pdf->writeHTML(pdf_html($doc, $label), true, false, true, false, '');
    // שורת תחתית: מסמך ממוחשב וקוד אימות
    $pdf->SetAutoPageBreak(false, 0);
    if ($pdf->GetY() > $pdf->getPageHeight() - ($sig ? 52 : 30)) $pdf->AddPage();
    if ($sig) pdf_stamp($pdf, $sig);
    $pdf->SetY(-24);
    $pdf->SetFont('dejavusans', '', 7.5);
    $pdf->SetTextColor(100, 100, 100);
    $pdf->Cell(0, 4, 'מסמך ממוחשב · ' . $b['bizName'] . ' · הופק ' . (new DateTime($doc['createdAt']))->setTimezone(new DateTimeZone('Asia/Jerusalem'))->format('d/m/Y H:i'), 0, 1, 'C');
    $pdf->Cell(0, 4, 'קוד אימות: ' . strtoupper(implode('-', str_split(substr($hash, 0, 16), 4))), 0, 1, 'C');
    return $pdf->Output('', 'S');
}

/* חותמת נראית בתחתית הדף, משמאל. לחיצה עליה ב-Adobe Reader פותחת את פרטי החתימה */
function pdf_stamp(TCPDF $pdf, array $m): void {
    $W = 82; $H = 17; $L = 14;
    $y = $pdf->getPageHeight() - 47;
    $fp = strtoupper(implode(':', str_split(openssl_x509_fingerprint($m['certs']['cert'], 'sha256'), 2)));
    $when = (new DateTime('now', new DateTimeZone('Asia/Jerusalem')))->format('d/m/Y H:i');
    $pdf->SetDrawColor(0, 168, 107);
    $pdf->SetFillColor(240, 250, 245);
    $pdf->SetLineWidth(0.4);
    $pdf->RoundedRect($L, $y, $W, $H, 1.5, '1111', 'DF');
    $pdf->SetTextColor(0, 90, 58);
    // במצב ימין-לשמאל, SetX נמדד מהקצה הימני של הדף
    $pdf->SetXY($pdf->getPageWidth() - $L - $W + 2, $y + 1.5);
    $pdf->SetFont('dejavusans', 'B', 8);
    $pdf->Cell($W - 4, 4.5, '✓ חתום דיגיטלית על ידי ' . $m['name'], 0, 2, 'R');
    $pdf->SetFont('dejavusans', '', 7);
    $pdf->SetTextColor(60, 60, 60);
    $pdf->Cell($W - 4, 4, 'מועד החתימה: ' . $when, 0, 2, 'R');
    $pdf->SetFont('dejavusansmono', '', 6.3);
    $pdf->Cell($W - 4, 4, 'SHA-256: ' . substr($fp, 0, 47), 0, 2, 'R');
    $pdf->setSignatureAppearance($L, $y, $W, $H, -1, 'Signature');
}

function pdf_sign(TCPDF $pdf): ?array {
    $m = sig_material();
    if (!$m) return null;
    $certs = $m['certs'];
    $extra = '';
    if (!empty($certs['extracerts'])) {
        $extra = tempnam(sys_get_temp_dir(), 'pay');
        file_put_contents($extra, implode("\n", $certs['extracerts']));
    }
    $pdf->setSignature($certs['cert'], $certs['pkey'], '', $extra, 2, [
        'Name' => $m['name'], 'Reason' => $m['reason'],
        'Location' => 'IL', 'ContactInfo' => (string)(settings()['email'] ?? ''),
    ]);
    return $m;
}

/* המקור נוצר מיד בעת ההפקה ונשמר בארכיון. הקובץ והגיבוב שלו נעולים */
function pdf_archive_original(string $id): void {
    $r = find_doc($id);
    if (!$r || $r['pdf_file']) return;
    $doc = json_decode($r['payload'], true);
    $bytes = pdf_build($doc, 'מקור', $r['hash']);
    $name = $r['type'] . '-' . $r['number'] . '-' . $r['id'] . '.pdf';
    $path = storage_dir('pdf') . '/' . $name;
    if (file_put_contents($path, $bytes, LOCK_EX) === false) throw new ApiError('שמירת קובץ המקור נכשלה');
    @chmod($path, 0440);
    db()->prepare('UPDATE docs SET pdf_file = ?, pdf_sha256 = ? WHERE business_id = ? AND id = ? AND pdf_file IS NULL')->execute([$name, hash('sha256', $bytes), bid(), $id]);
}

function pdf_download(string $id, bool $copy): void {
    $r = find_doc($id);
    if (!$r) throw new ApiError('המסמך לא נמצא', 404);
    $doc = json_decode($r['payload'], true);
    $original = !$copy && (int)$r['print_count'] === 0;
    if ($original) {
        if (!$r['pdf_file']) { pdf_archive_original($id); $r = find_doc($id); }
        $bytes = file_get_contents(storage_dir('pdf') . '/' . basename((string)$r['pdf_file']));
        if ($bytes === false || hash('sha256', $bytes) !== $r['pdf_sha256']) throw new ApiError('קובץ המקור בארכיון פגום. הריצו בדיקת שלמות.');
        db()->prepare('UPDATE docs SET print_count = print_count + 1 WHERE business_id = ? AND id = ?')->execute([bid(), $id]);
        audit('print', $id, 'הורדת PDF מקור');
    } else {
        $bytes = pdf_build($doc, 'העתק נאמן למקור', $r['hash']);
        if (!$copy) db()->prepare('UPDATE docs SET print_count = print_count + 1 WHERE business_id = ? AND id = ?')->execute([bid(), $id]);
        audit('copy', $id, 'הורדת PDF העתק');
    }
    $fname = TYPES[$r['type']]['name'] . ' ' . $r['number'] . ($original ? '' : ' - העתק') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($bytes));
    header("Content-Disposition: attachment; filename=\"" . $r['type'] . '-' . $r['number'] . ".pdf\"; filename*=UTF-8''" . rawurlencode($fname));
    header('Cache-Control: private, no-store');
    echo $bytes;
}
