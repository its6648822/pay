<?php
/* נקודת הכניסה של ה-API: api/index.php?a=<פעולה> */
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/docs.php';
require __DIR__ . '/pdf.php';
require __DIR__ . '/ita.php';
require __DIR__ . '/bkmv.php';
require __DIR__ . '/cert.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$a = (string)($_GET['a'] ?? '');
try {
    switch ($a) {
        case 'session':
            $hasUser = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
            out(['server' => true, 'needsSetup' => !$hasUser, 'loggedIn' => $hasUser && logged_in(), 'user' => $_SESSION['user'] ?? '']);
            break;

        case 'setup': // יצירת המשתמש הראשון בלבד
            start_session();
            if (($_SERVER['HTTP_X_PAY'] ?? '') !== '1') throw new ApiError('בקשה לא מורשית', 403);
            if ((int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) throw new ApiError('המערכת כבר הוגדרה', 409);
            $b = body();
            $u = str($b['username'] ?? '', 100);
            $p = (string)($b['password'] ?? '');
            if ($u === '' || mb_strlen($p) < 10) throw new ApiError('יש לבחור שם משתמש וסיסמה של 10 תווים לפחות');
            db()->prepare('INSERT INTO users (username, pass_hash, created_at) VALUES (?, ?, ?)')->execute([$u, password_hash($p, PASSWORD_DEFAULT), now()]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)db()->lastInsertId();
            $_SESSION['user'] = $u;
            kv_set('counters', counters());
            audit('setup', '', $u);
            out(['ok' => true]);
            break;

        case 'login':
            start_session();
            if (($_SERVER['HTTP_X_PAY'] ?? '') !== '1') throw new ApiError('בקשה לא מורשית', 403);
            $ip = client_ip();
            $since = gmdate('Y-m-d H:i:s', time() - 900);
            $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?');
            $st->execute([$ip, $since]);
            if ((int)$st->fetchColumn() >= 8) throw new ApiError('יותר מדי ניסיונות. נסו שוב בעוד 15 דקות.', 429);
            $b = body();
            $st = db()->prepare('SELECT * FROM users WHERE username = ?');
            $st->execute([str($b['username'] ?? '', 100)]);
            $user = $st->fetch();
            if (!$user || !password_verify((string)($b['password'] ?? ''), $user['pass_hash'])) {
                db()->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$ip, now()]);
                usleep(400000);
                throw new ApiError('שם משתמש או סיסמה שגויים', 401);
            }
            db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$user['id'];
            $_SESSION['user'] = $user['username'];
            audit('login', '', $user['username']);
            out(['ok' => true]);
            break;

        case 'logout':
            start_session();
            $_SESSION = [];
            session_destroy();
            out(['ok' => true]);
            break;

        case 'password':
            require_login();
            $b = body();
            $st = db()->prepare('SELECT * FROM users WHERE id = ?');
            $st->execute([$_SESSION['uid']]);
            $user = $st->fetch();
            if (!password_verify((string)($b['current'] ?? ''), $user['pass_hash'])) throw new ApiError('הסיסמה הנוכחית שגויה', 401);
            if (mb_strlen((string)($b['next'] ?? '')) < 10) throw new ApiError('הסיסמה החדשה צריכה לכלול 10 תווים לפחות');
            db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash((string)$b['next'], PASSWORD_DEFAULT), $user['id']]);
            audit('password');
            out(['ok' => true]);
            break;

        case 'state':
            require_login();
            out(state());
            break;

        case 'sync':
            require_login();
            save_sync(body());
            out(['ok' => true, 'counters' => counters()]);
            break;

        case 'log': // פעולות שמתבצעות בדפדפן: שליחה, גיבוי, עדכון הגדרות
            require_login();
            $b = body();
            $kind = in_array($b['kind'] ?? '', ['send', 'backup', 'settings'], true) ? $b['kind'] : 'other';
            audit($kind, str($b['docId'] ?? '', 40), str($b['info'] ?? '', 500));
            out(['ok' => true]);
            break;

        case 'issue':
            require_login();
            out(issue_doc(body()));
            break;

        case 'print': // רישום הדפסה מהדפדפן. ההדפסה הראשונה היא המקור
            require_login();
            $b = body();
            $r = find_doc(str($b['id'] ?? '', 40));
            if (!$r) throw new ApiError('המסמך לא נמצא', 404);
            $copy = !empty($b['copy']) || (int)$r['print_count'] > 0;
            if (empty($b['copy'])) db()->prepare('UPDATE docs SET print_count = print_count + 1 WHERE id = ?')->execute([$r['id']]);
            audit($copy ? 'copy' : 'print', $r['id'], 'הדפסה');
            out(['label' => $copy ? (empty($b['copy']) ? 'העתק נאמן למקור' : 'העתק') : 'מקור', 'printCount' => (int)$r['print_count'] + (empty($b['copy']) ? 1 : 0)]);
            break;

        case 'pdf':
            require_login();
            pdf_download(str($_GET['id'] ?? '', 40), !empty($_GET['copy']));
            break;

        case 'cancel':
            require_login();
            cancel_doc(str(body()['id'] ?? '', 40));
            out(['ok' => true]);
            break;

        case 'verify':
            require_login();
            $id = isset($_GET['id']) ? str($_GET['id'], 40) : null;
            $p = verify_docs($id);
            out(['ok' => !$p, 'problems' => $p, 'count' => (int)db()->query('SELECT COUNT(*) FROM docs')->fetchColumn()]);
            break;

        case 'import':
            require_login();
            out(import_local(body()));
            break;

        case 'bkmv':
            require_login();
            bkmv_download(valid_date($_GET['from'] ?? ''), valid_date($_GET['to'] ?? ''));
            break;

        case 'cert_create':
            require_login();
            out(cert_create(body()));
            break;

        case 'cert_download':
            require_login();
            cert_download();
            break;

        case 'ita_connect':
            require_login();
            ita_connect();
            break;

        case 'ita_callback':
            require_login();
            ita_callback();
            break;

        case 'ita_disconnect':
            require_login();
            kv_set('ita_tokens', null);
            audit('ita', '', 'ניתוק מרשות המסים');
            out(['ok' => true]);
            break;

        default:
            throw new ApiError('פעולה לא מוכרת', 404);
    }
} catch (ApiError $e) {
    out(['error' => $e->getMessage()], $e->getCode() ?: 400);
} catch (Throwable $e) {
    error_log('pay api: ' . $e);
    out(['error' => 'שגיאת שרת. פרטים ביומן השגיאות של השרת.'], 500);
}
