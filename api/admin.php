<?php
/*
 * ניהול המערכת: עסקים ומשתמשים. רק למשתמש בתפקיד admin.
 * מסמכים לא נמחקים לעולם (חובת שמירה), ולכן עסק אפשר להשבית אבל לא למחוק.
 */
declare(strict_types=1);

const ADMIN_BIZ_KEYS = ['bizName', 'bizType', 'taxId', 'address', 'phone', 'email'];

function valid_username(string $u): string {
    $u = str($u, 100);
    if (!preg_match('/^[\p{L}\p{N}._@-]{3,100}$/u', $u)) throw new ApiError('שם משתמש: 3 תווים לפחות, אותיות, ספרות ונקודה, מקף, קו תחתון או @ בלבד');
    $st = db()->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
    $st->execute([$u]);
    if ((int)$st->fetchColumn()) throw new ApiError('שם המשתמש כבר תפוס');
    return $u;
}
function valid_password($p): string {
    $p = (string)$p;
    if (mb_strlen($p) < 10) throw new ApiError('הסיסמה צריכה לכלול 10 תווים לפחות');
    return $p;
}

/* פעולה בהקשר של עסק אחר (הגדרות, יומן), ואז חזרה לעסק של המנהל */
function as_business(int $b, callable $fn) {
    $mine = bid();
    set_bid($b);
    try { return $fn(); } finally { set_bid($mine); }
}

function admin_find_business(int $id): array {
    $st = db()->prepare('SELECT * FROM businesses WHERE id = ?');
    $st->execute([$id]);
    $b = $st->fetch();
    if (!$b) throw new ApiError('העסק לא נמצא', 404);
    return $b;
}

function admin_list(): array {
    $stats = [];
    foreach (db()->query('SELECT business_id, COUNT(*) AS n, MAX(doc_date) AS last FROM docs GROUP BY business_id')->fetchAll() as $r)
        $stats[(int)$r['business_id']] = $r;
    $users = [];
    foreach (db()->query('SELECT id, business_id, username, role, active, created_at, last_login FROM users ORDER BY id')->fetchAll() as $u)
        $users[(int)$u['business_id']][] = ['id' => (int)$u['id'], 'username' => $u['username'], 'role' => $u['role'], 'active' => (bool)(int)$u['active'],
            'created' => $u['created_at'], 'lastLogin' => $u['last_login']];
    $out = [];
    foreach (db()->query('SELECT * FROM businesses ORDER BY id')->fetchAll() as $b) {
        $id = (int)$b['id'];
        $s = as_business($id, 'settings');
        $biz = [];
        foreach (ADMIN_BIZ_KEYS as $k) $biz[$k] = $s[$k];
        $out[] = ['id' => $id, 'name' => $s['bizName'] ?: $b['name'], 'active' => (bool)(int)$b['active'], 'created' => $b['created_at'],
            'settings' => $biz, 'docs' => (int)($stats[$id]['n'] ?? 0), 'lastDoc' => $stats[$id]['last'] ?? null, 'users' => $users[$id] ?? []];
    }
    return ['businesses' => $out, 'me' => (int)current_user()['id']];
}

function admin_create_business(array $in): array {
    $name = str($in['name'] ?? '', 200);
    if ($name === '') throw new ApiError('יש להזין את שם העסק');
    $u = valid_username((string)($in['username'] ?? ''));
    $p = valid_password($in['password'] ?? '');
    tx_begin();
    try {
        db()->prepare('INSERT INTO businesses (name, active, created_at) VALUES (?, 1, ?)')->execute([$name, now()]);
        $id = (int)db()->lastInsertId();
        db()->prepare("INSERT INTO users (username, pass_hash, created_at, business_id, role, active) VALUES (?, ?, ?, ?, 'user', 1)")
            ->execute([$u, password_hash($p, PASSWORD_DEFAULT), now(), $id]);
        as_business($id, function () use ($name, $in, $u) {
            $s = settings();
            $s['bizName'] = $name;
            foreach (['bizType', 'taxId'] as $k) if (isset($in[$k])) $s[$k] = str($in[$k], 40);
            if (!in_array($s['bizType'], ['morshe', 'company', 'patur'], true)) $s['bizType'] = 'morshe';
            kv_set('settings', $s);
            kv_set('counters', counters());
            audit('admin', '', 'העסק נפתח על ידי מנהל המערכת · משתמש ' . $u);
        });
        audit('admin', '', "פתיחת עסק $id: $name · משתמש $u");
        tx_commit();
    } catch (Throwable $e) { tx_rollback(); throw $e; }
    return ['id' => $id];
}

function admin_update_business(array $in): void {
    $b = admin_find_business((int)($in['id'] ?? 0));
    $id = (int)$b['id'];
    if (array_key_exists('active', $in)) {
        $on = !empty($in['active']);
        if (!$on && $id === bid()) throw new ApiError('אי אפשר להשבית את העסק שאתה מחובר אליו');
        db()->prepare('UPDATE businesses SET active = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
        audit('admin', '', ($on ? 'הפעלת' : 'השבתת') . " עסק $id");
    }
    if (isset($in['settings']) && is_array($in['settings'])) {
        as_business($id, function () use ($in) {
            $s = settings();
            foreach (ADMIN_BIZ_KEYS as $k) if (array_key_exists($k, $in['settings'])) $s[$k] = str($in['settings'][$k], 300);
            if (!in_array($s['bizType'], ['morshe', 'company', 'patur'], true)) $s['bizType'] = 'morshe';
            kv_set('settings', $s);
            audit('admin', '', 'פרטי העסק עודכנו על ידי מנהל המערכת');
        });
        $name = str($in['settings']['bizName'] ?? '', 200);
        if ($name !== '') db()->prepare('UPDATE businesses SET name = ? WHERE id = ?')->execute([$name, $id]);
        audit('admin', '', "עדכון פרטי עסק $id");
    }
}

function admin_add_user(array $in): array {
    $b = admin_find_business((int)($in['businessId'] ?? 0));
    $u = valid_username((string)($in['username'] ?? ''));
    $p = valid_password($in['password'] ?? '');
    $role = ($in['role'] ?? '') === 'admin' && (int)$b['id'] === 1 ? 'admin' : 'user';
    db()->prepare('INSERT INTO users (username, pass_hash, created_at, business_id, role, active) VALUES (?, ?, ?, ?, ?, 1)')
        ->execute([$u, password_hash($p, PASSWORD_DEFAULT), now(), (int)$b['id'], $role]);
    audit('admin', '', "משתמש חדש $u בעסק {$b['id']}" . ($role === 'admin' ? ' (מנהל מערכת)' : ''));
    return ['id' => (int)db()->lastInsertId()];
}

function admin_update_user(array $in): void {
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([(int)($in['id'] ?? 0)]);
    $u = $st->fetch();
    if (!$u) throw new ApiError('המשתמש לא נמצא', 404);
    $self = (int)$u['id'] === (int)current_user()['id'];
    $admins = fn() => (int)db()->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1")->fetchColumn();

    if (!empty($in['delete'])) {
        if ($self) throw new ApiError('אי אפשר למחוק את המשתמש שאתה מחובר איתו');
        if ($u['role'] === 'admin' && (int)$u['active'] && $admins() <= 1) throw new ApiError('חייב להישאר לפחות מנהל מערכת פעיל אחד');
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([$u['id']]);
        audit('admin', '', "מחיקת משתמש {$u['username']}");
        return;
    }
    if (array_key_exists('active', $in)) {
        $on = !empty($in['active']);
        if (!$on && $self) throw new ApiError('אי אפשר להשבית את המשתמש שאתה מחובר איתו');
        if (!$on && $u['role'] === 'admin' && $admins() <= 1) throw new ApiError('חייב להישאר לפחות מנהל מערכת פעיל אחד');
        db()->prepare('UPDATE users SET active = ? WHERE id = ?')->execute([$on ? 1 : 0, $u['id']]);
        audit('admin', '', ($on ? 'הפעלת' : 'השבתת') . " משתמש {$u['username']}");
    }
    if (isset($in['role'])) {
        $role = $in['role'] === 'admin' ? 'admin' : 'user';
        if ($role === 'admin' && (int)$u['business_id'] !== 1) throw new ApiError('מנהל מערכת חייב להיות משתמש של העסק הראשי');
        if ($role === 'user' && $self) throw new ApiError('אי אפשר להסיר את הרשאת הניהול מעצמך');
        db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $u['id']]);
        audit('admin', '', "תפקיד {$u['username']}: " . ($role === 'admin' ? 'מנהל מערכת' : 'משתמש'));
    }
    if (isset($in['password'])) {
        $p = valid_password($in['password']);
        db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($p, PASSWORD_DEFAULT), $u['id']]);
        audit('admin', '', "איפוס סיסמה למשתמש {$u['username']}");
    }
}
