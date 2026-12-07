<?php
/*
 * הגדרות השרת.
 * העתיקו את הקובץ הזה ל-config.php (באותה תיקייה) ומלאו את הערכים.
 * config.php לא נשמר ב-Git, כדי שהסיסמאות לא יגיעו למאגר.
 */
return [
    // מסד הנתונים. ב-Hostinger: hPanel ← Databases ← MySQL Databases
    'db' => [
        'dsn'  => 'mysql:host=localhost;dbname=u000000000_pay;charset=utf8mb4',
        'user' => 'u000000000_pay',
        'pass' => 'CHANGE_ME',
    ],

    // מחרוזת אקראית ארוכה (לפחות 32 תווים). משמשת להצפנת אסימוני רשות המסים.
    'secret' => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING',

    // תיקיית אחסון לקובצי PDF ולתעודה. ברירת מחדל: api/storage (חסומה לגישה מהרשת)
    'storage' => __DIR__ . '/storage',

    // חתימה אלקטרונית על קובצי ה-PDF.
    // קובץ PKCS#12 (‏.p12 / ‏.pfx) מגורם מאשר, שמועלה לתיקיית האחסון.
    'signature' => [
        'enabled'  => false,
        'p12_file' => __DIR__ . '/storage/certificate.p12',
        'password' => '',
        'name'     => '',      // שם החותם שיופיע בחתימה
        'reason'   => 'מקור חשבונאי ממוחשב',
    ],

    // חיבור ל"חשבוניות ישראל" ברשות המסים (מספרי הקצאה).
    // הפרטים מתקבלים לאחר רישום התוכנה ורישום כמפתח באתר ה-API של רשות המסים.
    'ita' => [
        'enabled'         => false,
        'environment'     => 'sandbox',     // sandbox או production
        'client_id'       => '',
        'client_secret'   => '',
        'software_number' => '',            // מספר רישום התוכנה ברשות המסים
        'redirect_uri'    => 'https://YOUR-DOMAIN/api/index.php?a=ita_callback',
        'scope'           => 'scope',
    ],

    // פרטי התוכנה לקובץ המבנה האחיד (INI.TXT)
    'software' => [
        'name'       => 'Pay Invoices',
        'version'    => '1.0',
        'vendor_id'  => '',                 // מספר עוסק של יצרן התוכנה
        'vendor'     => '',
    ],
];
