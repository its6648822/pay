<?php
/* הפקת מסמכים בצד השרת: ניקוי קלט, בדיקות חובה, מספור אטומי ושרשרת גיבוב */
declare(strict_types=1);

const SEAL_FIELDS = ['id', 'type', 'number', 'date', 'due', 'customer', 'lines', 'discPct', 'inclVat', 'vatExempt',
    'exemptReason', 'vatRate', 'payments', 'withholding', 'allocation', 'notes', 'refId', 'createdAt', 'biz', 'totals'];

function valid_date($v): string {
    $v = (string)($v ?? '');
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)) ? $v : '';
}

function clean_draft(array $in): array {
    $type = (string)($in['type'] ?? '');
    if (!isset(TYPES[$type])) throw new ApiError('סוג מסמך לא תקין');
    $t = TYPES[$type];
    $c = is_array($in['customer'] ?? null) ? $in['customer'] : [];
    $lines = [];
    if ($t['lines']) foreach (($in['lines'] ?? []) as $l) {
        if (!is_array($l) || str($l['desc'] ?? '') === '') continue;
        $lines[] = ['desc' => str($l['desc'], 500), 'qty' => num($l['qty'] ?? 0), 'price' => num($l['price'] ?? 0), 'disc' => num($l['disc'] ?? 0)];
    }
    $pays = [];
    if ($t['pay']) foreach (($in['payments'] ?? []) as $p) {
        if (!is_array($p)) continue;
        $m = in_array($p['method'] ?? '', PAY_METHODS, true) ? $p['method'] : 'other';
        $row = ['method' => $m, 'date' => valid_date($p['date'] ?? '') ?: gmdate('Y-m-d'), 'amount' => r2(num($p['amount'] ?? 0))];
        foreach (['bank', 'branch', 'account', 'checkNo', 'cardType', 'card4', 'installments', 'ref'] as $k)
            if (isset($p[$k]) && str($p[$k]) !== '') $row[$k] = str($p[$k], 60);
        $pays[] = $row;
    }
    $s = settings();
    return [
        'type' => $type,
        'date' => valid_date($in['date'] ?? '') ?: gmdate('Y-m-d'),
        'due' => valid_date($in['due'] ?? ''),
        'customer' => [
            'name' => str($c['name'] ?? '', 200), 'taxId' => str($c['taxId'] ?? '', 20), 'address' => str($c['address'] ?? '', 300),
            'phone' => str($c['phone'] ?? '', 40), 'email' => str($c['email'] ?? '', 200),
            'kind' => ($c['kind'] ?? '') === 'private' ? 'private' : 'business', 'consent' => !empty($c['consent']),
        ],
        'lines' => $lines,
        'discPct' => $t['lines'] ? num($in['discPct'] ?? 0) : 0,
        'inclVat' => $t['lines'] && !empty($in['inclVat']),
        'vatExempt' => $t['lines'] && !empty($in['vatExempt']),
        'exemptReason' => str($in['exemptReason'] ?? '', 200),
        'vatRate' => isset($in['vatRate']) && $in['vatRate'] !== '' ? num($in['vatRate']) : num($s['vatRate']),
        'payments' => $pays,
        'withholding' => $t['pay'] ? r2(num($in['withholding'] ?? 0)) : 0,
        'allocation' => $t['invoice'] ? str($in['allocation'] ?? '', 20) : '',
        'notes' => str($in['notes'] ?? '', 2000),
        'refId' => str($in['refId'] ?? '', 40),
    ];
}

function needs_allocation(array $d, array $tot): bool {
    $thr = num(settings()['allocThreshold']);
    return TYPES[$d['type']]['invoice'] && $thr > 0 && $d['customer']['kind'] !== 'private' && $tot['net'] >= $thr;
}

/* שגיאות שחוסמות הפקה. אותם כללים כמו בדפדפן, כדי שאי אפשר לעקוף אותם */
function validate_draft(array $d, array $tot, bool $allocViaIta): array {
    $s = settings();
    $t = TYPES[$d['type']];
    $e = [];
    if (!trim($s['bizName']) || !trim($s['taxId']) || !trim($s['address']) || !trim($s['phone'])) $e[] = 'חסרים פרטי חובה של העסק (שם, מספר עוסק, כתובת, טלפון).';
    if ($s['bizType'] === 'patur' && !in_array($d['type'], PATUR_TYPES, true)) $e[] = 'עוסק פטור אינו רשאי להפיק מסמך מסוג זה.';
    if ($d['customer']['name'] === '') $e[] = 'יש להזין את שם הלקוח.';
    if ($t['lines']) {
        $ok = array_filter($d['lines'], fn($l) => $l['qty'] > 0);
        if (!$ok) $e[] = 'יש להזין לפחות שורת פריט אחת עם תיאור וכמות.';
        if ($t['fiscal'] && $tot['total'] <= 0) $e[] = 'סכום המסמך חייב להיות גדול מאפס.';
    }
    if ($t['pay']) {
        if (!$d['payments'] || $tot['paid'] <= 0) $e[] = 'יש להזין לפחות אמצעי תשלום אחד עם סכום.';
        foreach ($d['payments'] as $p) if ($p['amount'] <= 0) { $e[] = 'לכל אמצעי תשלום צריך סכום חיובי.'; break; }
        if ($t['lines'] && abs($tot['paid'] + $tot['withholding'] - $tot['total']) > 0.009) $e[] = 'סכום התשלומים צריך להיות שווה לסכום החשבונית.';
    }
    if ($t['invoice']) {
        if ($d['customer']['kind'] !== 'private' && $d['customer']['taxId'] === '') $e[] = 'לקוח עסקי: חובה לציין את מספר העוסק או הח.פ. שלו.';
        if ($d['allocation'] !== '' && !ctype_digit($d['allocation'])) $e[] = 'מספר ההקצאה יכול להכיל ספרות בלבד.';
        if (needs_allocation($d, $tot) && $d['allocation'] === '' && $d['type'] !== 'credit' && !$allocViaIta)
            $e[] = 'עסקה מעל סף ההקצאה ללקוח עסקי: חובה להזין מספר הקצאה מרשות המסים.';
    }
    if ($d['refId'] !== '' && !find_doc($d['refId'])) $e[] = 'מסמך הבסיס לא נמצא.';
    return $e;
}

function logo_ref(string $dataUrl): string {
    if ($dataUrl === '') return '';
    $ref = sha1($dataUrl);
    if (kv_get('logo_' . $ref) === null) kv_set('logo_' . $ref, $dataUrl);
    return $ref;
}

function biz_snapshot(): array {
    $s = settings();
    return ['bizName' => $s['bizName'], 'bizType' => $s['bizType'], 'taxId' => $s['taxId'], 'address' => $s['address'],
        'phone' => $s['phone'], 'email' => $s['email'], 'website' => $s['website'], 'logoRef' => logo_ref((string)$s['logo']),
        'bank' => $s['bank'], 'footer' => $s['footer']];
}

function seal_payload(array $doc): string {
    $o = [];
    foreach (SEAL_FIELDS as $k) $o[$k] = $doc[$k] ?? null;
    return canonical($o);
}

/* ---------- טרנזקציות ---------- */
function tx_begin(): void { is_mysql() ? db()->beginTransaction() : db()->exec('BEGIN IMMEDIATE'); }
function tx_commit(): void { is_mysql() ? db()->commit() : db()->exec('COMMIT'); }
function tx_rollback(): void {
    try { is_mysql() ? (db()->inTransaction() && db()->rollBack()) : db()->exec('ROLLBACK'); } catch (Throwable $e) {}
}

function find_doc(string $id): ?array {
    $st = db()->prepare('SELECT * FROM docs WHERE business_id = ? AND id = ?');
    $st->execute([bid(), $id]);
    $r = $st->fetch();
    return $r ?: null;
}

function biz_docs(): array {
    $st = db()->prepare('SELECT * FROM docs WHERE business_id = ? ORDER BY seq');
    $st->execute([bid()]);
    return $st->fetchAll();
}
function doc_count(): int {
    $st = db()->prepare('SELECT COUNT(*) FROM docs WHERE business_id = ?');
    $st->execute([bid()]);
    return (int)$st->fetchColumn();
}
function last_hash(): string {
    $st = db()->prepare('SELECT hash FROM docs WHERE business_id = ? ORDER BY seq DESC LIMIT 1');
    $st->execute([bid()]);
    return $st->fetchColumn() ?: '0';
}

function row_to_doc(array $r): array {
    $d = json_decode($r['payload'], true);
    $d['printCount'] = (int)$r['print_count'];
    $d['status'] = $r['status'];
    $d['hash'] = $r['hash'];
    $d['prevHash'] = $r['prev_hash'];
    $d['hasPdf'] = !empty($r['pdf_file']);
    return $d;
}

function issue_doc(array $in): array {
    $d = clean_draft($in);
    $s = settings();
    $tot = calc_doc($d, $s['bizType'] === 'patur');
    $ita = ita_ready() && needs_allocation($d, $tot) && $d['allocation'] === '' && $d['type'] !== 'credit';
    $errs = validate_draft($d, $tot, $ita);
    if ($errs) throw new ApiError(implode("\n", $errs), 422);

    tx_begin();
    try {
        if (is_mysql()) { kv_get('counters') === null && kv_set('counters', counters()); $l = db()->prepare("SELECT v FROM kv WHERE business_id = ? AND k = 'counters' FOR UPDATE"); $l->execute([bid()]); $l->fetch(); }
        $c = counters();
        $number = (int)$c[$d['type']];
        $doc = array_merge($d, ['id' => uid(), 'number' => $number, 'createdAt' => now_iso(), 'biz' => biz_snapshot(), 'totals' => $tot]);
        if ($ita) $doc['allocation'] = ita_request_allocation($doc);
        $prev = last_hash();
        $payload = seal_payload($doc);
        db()->prepare('INSERT INTO docs (business_id, id, type, number, doc_date, created_at, payload, hash, prev_hash, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([bid(), $doc['id'], $doc['type'], $number, $doc['date'], now(), $payload, chain_hash($prev, $payload), $prev, 'issued']);
        $c[$d['type']] = $number + 1;
        kv_set('counters', $c);
        if ($d['refId'] !== '') {
            $ref = find_doc($d['refId']);
            if ($ref && $ref['type'] === 'quote') db()->prepare("UPDATE docs SET status = 'converted' WHERE business_id = ? AND id = ?")->execute([bid(), $ref['id']]);
        }
        audit('issue', $doc['id'], TYPES[$doc['type']]['name'] . ' ' . $number . ' · ' . money($tot['total']) . ($ita ? ' · הקצאה ' . $doc['allocation'] : ''));
        tx_commit();
    } catch (Throwable $e) {
        tx_rollback();
        throw $e;
    }
    try { pdf_archive_original($doc['id']); } catch (Throwable $e) { error_log('PDF: ' . $e->getMessage()); audit('pdf_error', $doc['id'], $e->getMessage()); }
    return ['doc' => row_to_doc(find_doc($doc['id'])), 'counters' => counters()];
}

function cancel_doc(string $id): void {
    $r = find_doc($id);
    if (!$r) throw new ApiError('המסמך לא נמצא', 404);
    if (TYPES[$r['type']]['fiscal']) throw new ApiError('מסמך חשבונאי אינו ניתן לביטול. יש להפיק חשבונית זיכוי.');
    if ($r['status'] === 'cancelled') return;
    $st = db()->prepare("SELECT COUNT(*) FROM docs WHERE business_id = ? AND status <> 'cancelled' AND payload LIKE ?");
    $st->execute([bid(), '%"refId":' . json_encode($id) . '%']);
    if ((int)$st->fetchColumn()) throw new ApiError('לא ניתן לבטל מסמך שהופקו ממנו מסמכים אחרים.');
    db()->prepare("UPDATE docs SET status = 'cancelled' WHERE business_id = ? AND id = ?")->execute([bid(), $id]);
    audit('cancel', $id, TYPES[$r['type']]['name'] . ' ' . $r['number']);
}

/* בדיקת שלמות: שרשרת הגיבוב, רצף המספור וקובצי ה-PDF שבארכיון */
function verify_docs(?string $onlyId = null): array {
    $problems = [];
    $prev = '0';
    $last = [];
    foreach (biz_docs() as $r) {
        $label = TYPES[$r['type']]['name'] . ' ' . $r['number'];
        $mine = $onlyId === null || $onlyId === $r['id'];
        if ($mine) {
            if ($r['prev_hash'] !== $prev) $problems[] = "$label: רצף השרשרת נשבר (מסמך נמחק או הוכנס בדיעבד)";
            if (chain_hash($r['prev_hash'], $r['payload']) !== $r['hash']) $problems[] = "$label: תוכן המסמך שונה לאחר ההפקה";
            if ($r['pdf_file']) {
                $f = storage_dir('pdf') . '/' . basename($r['pdf_file']);
                if (!is_file($f)) $problems[] = "$label: קובץ המקור חסר בארכיון";
                elseif (hash_file('sha256', $f) !== $r['pdf_sha256']) $problems[] = "$label: קובץ המקור בארכיון שונה";
            }
            if (isset($last[$r['type']]) && (int)$r['number'] !== $last[$r['type']] + 1) $problems[] = "$label: פער במספור (מספר חסר או כפול)";
        }
        $last[$r['type']] = (int)$r['number'];
        $prev = $r['hash'];
    }
    return $problems;
}

/* ייבוא נתונים מהגרסה המקומית (localStorage). מותר רק כשאין עדיין מסמכים בשרת */
function import_local(array $db): array {
    if (doc_count() > 0) throw new ApiError('כבר יש מסמכים בשרת. ייבוא אפשרי רק לשרת ריק.');
    $docs = is_array($db['docs'] ?? null) ? $db['docs'] : [];
    tx_begin();
    try {
        save_sync(['settings' => $db['settings'] ?? [], 'customers' => $db['customers'] ?? [], 'items' => $db['items'] ?? []], true);
        $prev = '0';
        $c = counters();
        foreach ($docs as $x) {
            if (!isset(TYPES[$x['type'] ?? '']) || !isset($x['number'])) continue;
            $d = clean_draft($x);
            $biz = is_array($x['biz'] ?? null) ? $x['biz'] : [];
            $biz['logoRef'] = logo_ref((string)($biz['logo'] ?? ''));
            unset($biz['logo']);
            $tot = calc_doc($d, ($biz['bizType'] ?? '') === 'patur');
            $doc = array_merge($d, ['id' => str($x['id'] ?? uid(), 40), 'number' => (int)$x['number'],
                'createdAt' => str($x['createdAt'] ?? now_iso(), 40), 'biz' => $biz, 'totals' => $tot]);
            $payload = seal_payload($doc);
            $hash = chain_hash($prev, $payload);
            db()->prepare('INSERT INTO docs (business_id, id, type, number, doc_date, created_at, payload, hash, prev_hash, print_count, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([bid(), $doc['id'], $doc['type'], $doc['number'], $doc['date'], now(), $payload, $hash, $prev,
                    (int)($x['printCount'] ?? 0), in_array($x['status'] ?? '', ['cancelled', 'converted'], true) ? $x['status'] : 'issued']);
            $prev = $hash;
            $c[$doc['type']] = max((int)$c[$doc['type']], $doc['number'] + 1);
        }
        kv_set('counters', $c);
        audit('import', '', count($docs) . ' מסמכים יובאו מהדפדפן');
        tx_commit();
    } catch (Throwable $e) {
        tx_rollback();
        throw $e;
    }
    return ['imported' => count($docs)];
}

/* שמירת הגדרות, לקוחות ופריטים */
function save_sync(array $in, bool $inTx = false): void {
    if (isset($in['settings']) && is_array($in['settings'])) {
        $s = settings();
        foreach (SETTINGS_KEYS as $k) if (array_key_exists($k, $in['settings'])) {
            $v = $in['settings'][$k];
            $s[$k] = in_array($k, ['vatRate', 'allocThreshold', 'payDays'], true) ? num($v) : ($k === 'logo' ? (string)$v : str($v, 2000));
        }
        if (!in_array($s['bizType'], ['morshe', 'company', 'patur'], true)) $s['bizType'] = 'morshe';
        if (strlen((string)$s['logo']) > 600000) throw new ApiError('קובץ הלוגו גדול מדי');
        kv_set('settings', $s);
        if (isset($in['settings']['counters']) && is_array($in['settings']['counters'])) {
            $c = counters();
            foreach ($in['settings']['counters'] as $t => $n) {
                if (!isset(TYPES[$t])) continue;
                $st = db()->prepare('SELECT COUNT(*) FROM docs WHERE business_id = ? AND type = ?');
                $st->execute([bid(), $t]);
                if (!(int)$st->fetchColumn()) $c[$t] = max(1, (int)$n);
            }
            kv_set('counters', $c);
        }
    }
    foreach (['customers', 'items'] as $tbl) {
        if (!isset($in[$tbl]) || !is_array($in[$tbl])) continue;
        $ids = [];
        foreach ($in[$tbl] as $row) {
            if (!is_array($row) || empty($row['id'])) continue;
            $id = str($row['id'], 40);
            $ids[] = $id;
            $clean = [];
            foreach ($row as $k => $v) if (is_string($k) && strlen($k) <= 30) $clean[$k] = is_bool($v) ? $v : (is_numeric($v) && !is_string($v) ? $v : str($v, 1000));
            $j = json_encode($clean, JSON_UNESCAPED_UNICODE);
            $sql = is_mysql() ? "INSERT INTO $tbl (business_id, id, data, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)"
                              : "INSERT INTO $tbl (business_id, id, data, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT(business_id, id) DO UPDATE SET data = excluded.data, updated_at = excluded.updated_at";
            db()->prepare($sql)->execute([bid(), $id, $j, now()]);
        }
        // רשומות שנמחקו בדפדפן
        $st = db()->prepare("SELECT id FROM $tbl WHERE business_id = ?");
        $st->execute([bid()]);
        foreach (array_diff($st->fetchAll(PDO::FETCH_COLUMN), $ids) as $gone) db()->prepare("DELETE FROM $tbl WHERE business_id = ? AND id = ?")->execute([bid(), $gone]);
    }
}

function state(): array {
    $docs = array_map('row_to_doc', biz_docs());
    $logos = [];
    foreach ($docs as $d) {
        $ref = $d['biz']['logoRef'] ?? '';
        if ($ref && !isset($logos[$ref])) $logos[$ref] = kv_get('logo_' . $ref, '');
    }
    $load = function ($t) { $st = db()->prepare("SELECT data FROM $t WHERE business_id = ?"); $st->execute([bid()]); return array_map(fn($r) => json_decode($r['data'], true), $st->fetchAll()); };
    $st = db()->prepare('SELECT at, kind, doc_id, info FROM audit WHERE business_id = ? ORDER BY id DESC LIMIT 2000');
    $st->execute([bid()]);
    $log = array_reverse($st->fetchAll());
    $log = array_map(fn($e) => ['at' => str_replace(' ', 'T', $e['at']) . 'Z', 'kind' => $e['kind'], 'docId' => $e['doc_id'], 'info' => $e['info']], $log);
    $s = settings();
    $s['counters'] = counters();
    return ['settings' => $s, 'customers' => $load('customers'), 'items' => $load('items'), 'docs' => $docs, 'log' => $log, 'logos' => $logos,
        'server' => ['ita' => ita_status(), 'signature' => sig_status(), 'user' => current_user()['username'], 'role' => current_user()['role'],
            'business' => current_user()['biz_name']]];
}
