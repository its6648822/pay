<?php
/*
 * עסק בדיקה לסימולטור המבנה האחיד: עסק נפרד עם מאות מסמכים מכל הסוגים על פני שנה,
 * כדי שהקובץ יכלול יותר מ-2,000 רשומות כנדרש בסימולטור. המסמכים מופקים דרך issue_doc
 * הרגיל (מספור, שרשרת גיבוב, ארכיון PDF), באצוות קטנות כדי לא לחרוג מזמן הבקשה בשרת.
 * פועל רק על עסק שנפתח כעסק בדיקה, כדי שלא יתערבב בעסק אמיתי.
 */
declare(strict_types=1);

const DEMO_BATCH = 30;

function demo_customers(): array {
    $names = ['אלון שיווק בע"מ', 'ברק הנדסה', 'גפן עיצובים', 'דקל תעשיות בע"מ', 'הדר יעוץ', 'ורד מערכות', 'זית אחזקות בע"מ',
        'חרמון לוגיסטיקה', 'טל תקשורת', 'יער פתרונות', 'כרמל מזון בע"מ', 'לביא אבטחה', 'מור הפקות', 'נחל בנייה', 'סהר תוכנה בע"מ'];
    $cities = ['תל אביב', 'חיפה', 'ירושלים', 'באר שבע', 'פתח תקווה', 'נתניה', 'ראשון לציון'];
    $out = [];
    foreach ($names as $i => $n) {
        // מספר עוסק בדיקה עם ספרת ביקורת תקינה
        $base = sprintf('51%06d', 100000 + $i * 7919);
        $sum = 0;
        foreach (str_split($base) as $k => $ch) { $v = (int)$ch * (($k % 2) + 1); $sum += $v > 9 ? $v - 9 : $v; }
        $out[] = ['id' => 'demo' . $i, 'name' => $n, 'taxId' => $base . ((10 - $sum % 10) % 10), 'kind' => 'business',
            'address' => 'רחוב הדוגמה ' . ($i + 3) . ', ' . $cities[$i % count($cities)], 'phone' => '03-55' . sprintf('%05d', $i * 131), 'email' => '', 'consent' => true];
    }
    foreach (['ישראל ישראלי', 'רות כהן', 'משה לוי', 'נועה פרץ', 'דוד מזרחי'] as $i => $n)
        $out[] = ['id' => 'demop' . $i, 'name' => $n, 'taxId' => '', 'kind' => 'private', 'address' => '', 'phone' => '050-12' . sprintf('%05d', $i * 977), 'email' => '', 'consent' => true];
    return $out;
}

function admin_demo_create(array $in): array {
    $taxId = preg_replace('/\D/', '', (string)($in['taxId'] ?? ''));
    if (strlen($taxId) !== 9) throw new ApiError('יש להזין מספר עוסק בן 9 ספרות לעסק הבדיקה');
    $target = max(100, min(3000, (int)($in['docs'] ?? 800)));
    $year = (int)gmdate('Y') - 1;
    $user = 'demo' . substr(bin2hex(random_bytes(3)), 0, 5);
    $pass = bin2hex(random_bytes(6));
    $r = admin_create_business(['name' => 'עסק בדיקה לסימולטור', 'bizType' => 'morshe', 'taxId' => $taxId, 'username' => $user, 'password' => $pass]);
    as_business($r['id'], function () use ($target, $year) {
        $s = settings();
        $s['address'] = 'רחוב הבדיקה 1, תל אביב';
        $s['phone'] = '03-0000000';
        kv_set('settings', $s);
        save_sync(['customers' => demo_customers()]);
        kv_set('demo', ['target' => $target, 'done' => 0, 'year' => $year, 'taxes' => []]);
    });
    return ['id' => $r['id'], 'username' => $user, 'password' => $pass, 'target' => $target, 'year' => $year];
}

/* אצווה אחת של מסמכים. נקרא שוב ושוב מהדפדפן עד שמגיעים ליעד */
function admin_demo_fill(array $in): array {
    $id = (int)($in['id'] ?? 0);
    admin_find_business($id);
    return as_business($id, function () {
        $st = kv_get('demo');
        if (!is_array($st)) throw new ApiError('אפשר למלא נתוני בדיקה רק בעסק שנפתח כעסק בדיקה');
        $cust = demo_customers();
        $items = [['ייעוץ עסקי', 450], ['שעת עבודה', 180], ['התקנה', 320], ['רישיון שנתי', 1200], ['תחזוקה חודשית', 260],
            ['עיצוב גרפי', 890], ['הדרכה', 540], ['ציוד היקפי', 75.5], ['משלוח', 35], ['פיתוח', 1450]];
        $days = (int)date('z', mktime(0, 0, 0, 12, 31, $st['year'])) + 1;
        $end = min($st['target'], $st['done'] + DEMO_BATCH);
        for ($i = $st['done']; $i < $end; $i++) {
            mt_srand(1000 + $i);
            $date = date('Y-m-d', mktime(0, 0, 0, 1, 1 + intdiv($i * $days, $st['target']), $st['year']));
            $c = $cust[mt_rand(0, count($cust) - 1)];
            $roll = mt_rand(1, 100);
            $lines = [];
            for ($k = 0, $n = mt_rand(1, 4); $k < $n; $k++) {
                [$desc, $price] = $items[mt_rand(0, count($items) - 1)];
                $lines[] = ['desc' => $desc, 'qty' => mt_rand(1, 4) * (mt_rand(1, 6) === 1 ? 0.5 : 1), 'price' => $price, 'disc' => mt_rand(1, 5) === 1 ? 10 : 0];
            }
            // מתחת לסף מספר ההקצאה, כדי שלא יידרש מספר הקצאה אמיתי לנתוני בדיקה
            while (count($lines) > 1 && array_sum(array_map(fn($l) => $l['qty'] * $l['price'], $lines)) > 3500) array_pop($lines);
            if ($lines[0]['qty'] * $lines[0]['price'] > 3500) $lines[0]['qty'] = 1;
            $base = ['date' => $date, 'customer' => $c, 'lines' => $lines, 'discPct' => mt_rand(1, 6) === 1 ? 5 : 0, 'inclVat' => mt_rand(1, 4) === 1];
            $pay = function (float $total, float $wh = 0) use ($date) {
                $left = r2($total - $wh);
                $m = ['cash', 'check', 'credit', 'transfer'][mt_rand(0, 3)];
                $p = ['method' => $m, 'date' => $date, 'amount' => $left];
                if ($m === 'check') $p += ['bank' => (string)mt_rand(10, 20), 'branch' => (string)mt_rand(100, 999), 'account' => (string)mt_rand(100000, 999999), 'checkNo' => (string)mt_rand(1000, 9999)];
                if ($m === 'credit') $p += ['cardType' => ['visa', 'mastercard', 'isracard'][mt_rand(0, 2)], 'card4' => (string)mt_rand(1000, 9999), 'installments' => mt_rand(1, 3) === 1 ? 3 : 1];
                if ($m === 'transfer') $p += ['bank' => '12', 'branch' => '600', 'account' => (string)mt_rand(100000, 999999)];
                // חלק מהתשלומים מפוצלים לשני אמצעים
                if ($left > 400 && mt_rand(1, 4) === 1) { $a = r2($left / 2); return [array_merge($p, ['amount' => $a]), ['method' => 'cash', 'date' => $date, 'amount' => r2($left - $a)]]; }
                return [$p];
            };
            if ($roll <= 32) {
                $r = issue_doc(['type' => 'tax'] + $base);
                if ($c['kind'] === 'business') $st['taxes'][] = ['id' => $r['doc']['id'], 'total' => $r['doc']['totals']['total']];
            } elseif ($roll <= 52) {
                $tot = calc_doc(clean_draft(['type' => 'taxreceipt'] + $base), false)['total'];
                issue_doc(['type' => 'taxreceipt', 'payments' => $pay($tot)] + $base);
            } elseif ($roll <= 74) {
                $ref = $st['taxes'] ? array_shift($st['taxes']) : null;
                $amount = $ref ? $ref['total'] : (float)mt_rand(200, 3000);
                $wh = $ref && mt_rand(1, 5) === 1 ? r2($amount * 0.05) : 0;
                issue_doc(['type' => 'receipt', 'date' => $date, 'customer' => $c, 'refId' => $ref['id'] ?? '', 'withholding' => $wh, 'payments' => $pay($amount, $wh)]);
            } elseif ($roll <= 82 && $st['taxes']) {
                $ref = $st['taxes'][mt_rand(0, count($st['taxes']) - 1)];
                $doc = find_doc($ref['id']);
                $rc = json_decode($doc['payload'], true)['customer'];
                issue_doc(['type' => 'credit', 'date' => $date, 'customer' => $rc, 'refId' => $ref['id'], 'lines' => [['desc' => 'זיכוי בגין החזרה', 'qty' => 1, 'price' => 100]]]);
            } elseif ($roll <= 91) {
                $r = issue_doc(['type' => 'delivery'] + $base);
                if (mt_rand(1, 5) === 1) cancel_doc($r['doc']['id']);
            } elseif ($roll <= 96) {
                $r = issue_doc(['type' => 'proforma'] + $base);
                if (mt_rand(1, 6) === 1) cancel_doc($r['doc']['id']);
            } else {
                issue_doc(['type' => 'quote'] + $base);
            }
        }
        $st['done'] = $end;
        kv_set('demo', $st);
        return ['done' => $st['done'], 'target' => $st['target'], 'year' => $st['year']];
    });
}
