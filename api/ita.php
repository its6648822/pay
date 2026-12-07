<?php
/*
 * חיבור ל"חשבוניות ישראל" ברשות המסים: הרשאה חד-פעמית (OAuth2) ובקשת מספר הקצאה בעת הפקה.
 *
 * חשוב: הכתובות ושמות השדות נכתבו לפי מבנה ה-API הפומבי של רשות המסים, וצריך לאמת אותם
 * מול התיעוד העדכני בפורטל המפתחים של הרשות לפני שימוש בסביבת הייצור. אפשר לעדכן את הכתובות
 * בקובץ config.php תחת ita.urls בלי לשנות קוד.
 */
declare(strict_types=1);

function ita_cfg(): array {
    $c = cfg('ita') ?? [];
    $base = ($c['environment'] ?? 'sandbox') === 'production'
        ? 'https://openapi.taxes.gov.il/shaam/production/'
        : 'https://openapi.taxes.gov.il/shaam/tsandbox/';
    $c['urls'] = array_merge([
        'authorize' => $base . 'longtimetoken/oauth2/authorize',
        'token'     => $base . 'longtimetoken/oauth2/token',
        'approval'  => $base . 'Invoices/v1/Approval',
    ], $c['urls'] ?? []);
    return $c;
}

function ita_status(): array {
    $c = cfg('ita') ?? [];
    return ['enabled' => !empty($c['enabled']), 'connected' => !empty($c['enabled']) && (bool)kv_get('ita_tokens'), 'environment' => $c['environment'] ?? ''];
}
function ita_ready(): bool { $s = ita_status(); return $s['enabled'] && $s['connected']; }

function ita_connect(): void {
    $c = ita_cfg();
    if (empty($c['enabled']) || empty($c['client_id'])) throw new ApiError('החיבור לרשות המסים לא הוגדר בקובץ config.php');
    $_SESSION['ita_state'] = bin2hex(random_bytes(16));
    header('Location: ' . $c['urls']['authorize'] . '?' . http_build_query([
        'response_type' => 'code', 'client_id' => $c['client_id'], 'redirect_uri' => $c['redirect_uri'],
        'scope' => $c['scope'] ?? 'scope', 'state' => $_SESSION['ita_state'],
    ]));
}

function ita_callback(): void {
    $c = ita_cfg();
    if (empty($_GET['state']) || !hash_equals((string)($_SESSION['ita_state'] ?? ''), (string)$_GET['state'])) throw new ApiError('בקשת ההרשאה פגה או אינה תקינה');
    unset($_SESSION['ita_state']);
    if (empty($_GET['code'])) throw new ApiError('רשות המסים לא אישרה את החיבור: ' . str($_GET['error_description'] ?? $_GET['error'] ?? ''));
    ita_store_tokens(ita_token_request(['grant_type' => 'authorization_code', 'code' => (string)$_GET['code'], 'redirect_uri' => $c['redirect_uri']]));
    audit('ita', '', 'חיבור לרשות המסים');
    header('Location: ../#settings');
}

function ita_token_request(array $params): array {
    $c = ita_cfg();
    $res = http_post($c['urls']['token'], http_build_query($params), [
        'Content-Type: application/x-www-form-urlencoded',
        'Authorization: Basic ' . base64_encode($c['client_id'] . ':' . $c['client_secret']),
    ]);
    $j = json_decode($res['body'], true);
    if ($res['code'] !== 200 || empty($j['access_token'])) throw new ApiError('קבלת הרשאה מרשות המסים נכשלה (' . $res['code'] . ')');
    return $j;
}

function ita_store_tokens(array $j): void {
    $old = ita_tokens();
    kv_set('ita_tokens', seal_secret(json_encode([
        'access' => $j['access_token'],
        'refresh' => $j['refresh_token'] ?? ($old['refresh'] ?? ''),
        'expires' => time() + (int)($j['expires_in'] ?? 3600) - 60,
    ])));
}

function ita_tokens(): ?array {
    $sealed = kv_get('ita_tokens');
    if (!$sealed) return null;
    $p = open_secret((string)$sealed);
    return $p ? json_decode($p, true) : null;
}

function ita_access_token(): string {
    $t = ita_tokens();
    if (!$t) throw new ApiError('אין חיבור פעיל לרשות המסים');
    if ($t['expires'] > time()) return $t['access'];
    if (empty($t['refresh'])) throw new ApiError('ההרשאה מרשות המסים פגה. יש להתחבר מחדש בהגדרות.');
    ita_store_tokens(ita_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh']]));
    return ita_tokens()['access'];
}

/* בקשת מספר הקצאה. נקראת בתוך הטרנזקציה של ההפקה: כישלון מבטל את ההפקה והמספר לא נצרך */
function ita_request_allocation(array $doc): string {
    $c = ita_cfg();
    $tot = $doc['totals'];
    $rate = (float)$tot['rate'];
    $netOf = fn($x) => $doc['inclVat'] && $rate ? r2($x / (1 + $rate / 100)) : r2($x);
    $items = [];
    foreach ($doc['lines'] as $i => $l) {
        $lineNet = $netOf($tot['lines'][$i]);
        $items[] = [
            'Index' => $i + 1, 'Catalog_ID' => '', 'Category' => 0, 'Description' => $l['desc'], 'Measure_Unit_Description' => '',
            'Quantity' => $l['qty'], 'Price_Per_Unit' => $netOf($l['price']), 'Discount' => r2($netOf($l['qty'] * $l['price']) - $lineNet),
            'Total_Amount' => $lineNet, 'VAT_Rate' => $rate, 'VAT_Amount' => r2($lineNet * $rate / 100),
        ];
    }
    $body = [
        'Invoice_ID' => (string)$doc['number'],
        'Invoice_Type' => TYPES[$doc['type']]['code'],
        'Vat_Number' => (int)$doc['biz']['taxId'],
        'Union_Vat_Number' => (int)$doc['biz']['taxId'],
        'Invoice_Reference_Number' => (string)$doc['number'],
        'Customer_VAT_Number' => (int)$doc['customer']['taxId'],
        'Customer_Name' => $doc['customer']['name'],
        'Invoice_Date' => $doc['date'],
        'Invoice_Issuance_Date' => gmdate('Y-m-d'),
        'Branch_ID' => '',
        'Accounting_Software_Number' => (int)($c['software_number'] ?? 0),
        'Client_Software_Key' => '',
        'Amount_Before_Discount' => r2($tot['net'] + $netOf($tot['discount'])),
        'Discount' => $netOf($tot['discount']),
        'Payment_Amount' => $tot['net'],
        'VAT_Amount' => $tot['vat'],
        'Payment_Amount_Including_VAT' => $tot['total'],
        'Invoice_Note' => mb_substr($doc['notes'], 0, 200),
        'Action' => 0,
        'Items' => $items,
    ];
    $res = http_post($c['urls']['approval'], json_encode($body, JSON_UNESCAPED_UNICODE), [
        'Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . ita_access_token(),
    ]);
    $j = json_decode($res['body'], true) ?: [];
    $num = (string)($j['Confirmation_Number'] ?? $j['confirmation_number'] ?? '');
    if ($res['code'] >= 300 || $num === '' || (isset($j['Approved']) && !$j['Approved'])) {
        $msg = $j['Message'] ?? $j['message'] ?? ('קוד ' . $res['code']);
        throw new ApiError('רשות המסים לא אישרה מספר הקצאה: ' . (is_string($msg) ? $msg : json_encode($msg, JSON_UNESCAPED_UNICODE)), 502);
    }
    return $num;
}

function http_post(string $url, string $body, array $headers): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10]);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) throw new ApiError('אין תקשורת עם רשות המסים: ' . $err, 502);
    return ['code' => $code, 'body' => (string)$out];
}
