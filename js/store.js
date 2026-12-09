/* שכבת נתונים: סוגי מסמכים, אחסון מקומי, חישובים ומספור רץ */
'use strict';

const TYPES = {
  quote:      { name: 'הצעת מחיר',          code: null, lines: true,  pay: false, fiscal: false, vat: true,  due: 'בתוקף עד' },
  delivery:   { name: 'תעודת משלוח',         code: 200,  lines: true,  pay: false, fiscal: false, vat: true },
  proforma:   { name: 'חשבונית עסקה',        code: 300,  lines: true,  pay: false, fiscal: false, vat: true,  due: 'לתשלום עד', billable: true },
  tax:        { name: 'חשבונית מס',          code: 305,  lines: true,  pay: false, fiscal: true,  vat: true,  due: 'לתשלום עד', billable: true, invoice: true },
  taxreceipt: { name: 'חשבונית מס / קבלה',   code: 320,  lines: true,  pay: true,  fiscal: true,  vat: true,  invoice: true },
  credit:     { name: 'חשבונית מס זיכוי',    code: 330,  lines: true,  pay: false, fiscal: true,  vat: true,  invoice: true, negative: true },
  receipt:    { name: 'קבלה',                code: 400,  lines: false, pay: true,  fiscal: true,  vat: false },
};
const TYPE_ORDER = ['tax', 'taxreceipt', 'receipt', 'proforma', 'credit', 'quote', 'delivery'];
const PATUR_TYPES = ['receipt', 'proforma', 'quote', 'delivery'];

const BIZ_TYPES = {
  morshe:  { name: 'עוסק מורשה', idLabel: 'עוסק מורשה' },
  company: { name: 'חברה בע"מ',  idLabel: 'ח.פ.' },
  patur:   { name: 'עוסק פטור',  idLabel: 'עוסק פטור' },
};

const PAY_METHODS = {
  cash:     'מזומן',
  check:    "צ'ק",
  credit:   'כרטיס אשראי',
  transfer: 'העברה בנקאית',
  app:      'אפליקציית תשלום',
  other:    'אחר',
};

const STATUS = {
  issued: 'הופק', open: 'פתוח', partial: 'שולם חלקית', paid: 'שולם',
  credited: 'זוכה', converted: 'הומר', cancelled: 'בוטל',
};

const DB_KEY = 'pay.db.v1';

function defaultDB() {
  const counters = {};
  Object.keys(TYPES).forEach(t => { counters[t] = 1; });
  return {
    settings: {
      bizName: '', bizType: 'morshe', taxId: '', address: '', phone: '', email: '', website: '',
      logo: '', vatRate: 18, allocThreshold: 5000, payDays: 30, bank: '', footer: '', defaultNotes: '',
      counters, lastBackup: '',
    },
    customers: [], items: [], docs: [], log: [],
  };
}

let DB = load();

function load() {
  try {
    const raw = localStorage.getItem(DB_KEY);
    if (!raw) return defaultDB();
    const data = JSON.parse(raw);
    const base = defaultDB();
    data.settings = Object.assign(base.settings, data.settings || {});
    data.settings.counters = Object.assign(base.settings.counters, (data.settings && data.settings.counters) || {});
    ['customers', 'items', 'docs', 'log'].forEach(k => { if (!Array.isArray(data[k])) data[k] = []; });
    return data;
  } catch (e) {
    console.error(e);
    return defaultDB();
  }
}

/* ---------- מצב שרת ----------
   כשהאתר רץ על שרת עם תיקיית api, הנתונים נשמרים במסד הנתונים והמסמכים מופקים בשרת.
   בלי שרת (קובץ מקומי או GitHub Pages) הכול נשמר בדפדפן כמו קודם. */
const API_URL = 'api/index.php';
let SERVER = null;
let LOGOS = {};
const LOG_KINDS_EXTRA = { setup: 'הגדרה ראשונית', login: 'כניסה', password: 'שינוי סיסמה', import: 'ייבוא נתונים', bkmv: 'ייצוא מבנה אחיד', ita: 'רשות המסים', cert: 'תעודת חתימה', admin: 'ניהול מערכת', pdf_error: 'שגיאת PDF', other: 'אחר' };

async function api(action, body) {
  let res;
  try {
    res = await fetch(API_URL + '?a=' + action, {
      method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin',
      headers: { 'X-Pay': '1', 'Content-Type': 'application/json' },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch (e) { throw new Error('אין תקשורת עם השרת'); }
  let j;
  try { j = await res.json(); } catch (e) { const er = new Error('תשובה לא תקינה מהשרת'); er.status = res.status; throw er; }
  if (!res.ok) { const er = new Error(j.error || 'שגיאה'); er.status = res.status; throw er; }
  return j;
}

async function loadServerState() {
  const st = await api('state');
  DB = { settings: st.settings, customers: st.customers, items: st.items, docs: st.docs, log: st.log };
  LOGOS = st.logos || {};
  SERVER = st.server || {};
  const na = document.getElementById('nav-admin');
  if (na) na.hidden = SERVER.role !== 'admin';
  const out = document.getElementById('nav-out');
  if (out) {
    out.hidden = !SERVER.user;
    document.getElementById('nav-user').textContent = 'מחובר כ-' + SERVER.user + (SERVER.business ? ' · ' + SERVER.business : '');
    document.getElementById('nav-logout').onclick = () => api('logout', {}).catch(() => {}).finally(() => { location.hash = ''; location.reload(); });
  }
}

async function syncServer() {
  try {
    const r = await api('sync', { settings: DB.settings, customers: DB.customers, items: DB.items });
    if (r.counters) DB.settings.counters = r.counters;
  } catch (e) {
    window.dispatchEvent(new CustomEvent('pay-error', { detail: 'השמירה בשרת נכשלה: ' + e.message }));
  }
}

function save() {
  if (SERVER) { clearTimeout(save.t); save.t = setTimeout(syncServer, 300); return true; }
  try {
    localStorage.setItem(DB_KEY, JSON.stringify(DB));
    return true;
  } catch (e) {
    console.error(e);
    return false;
  }
}

/* ---------- עזרים ---------- */
const uid = () => Date.now().toString(36) + Math.random().toString(36).slice(2, 7);
const r2 = n => Math.round((Number(n) + Number.EPSILON) * 100) / 100;
const num = v => { const n = parseFloat(String(v).replace(/,/g, '')); return isFinite(n) ? n : 0; };
const pad = n => String(n).padStart(2, '0');
const toISO = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
const today = () => toISO(new Date());
function addDays(iso, days) {
  const [y, m, d] = iso.split('-').map(Number);
  return toISO(new Date(y, m - 1, d + days));
}
function fmtDate(iso) {
  if (!iso) return '';
  const [y, m, d] = iso.split('-');
  return d + '/' + m + '/' + y;
}
const moneyFmt = new Intl.NumberFormat('he-IL', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const money = n => '₪' + moneyFmt.format(r2(n || 0));
const esc = s => String(s == null ? '' : s)
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
  .replace(/"/g, '&quot;').replace(/'/g, '&#39;');

const isPatur = () => DB.settings.bizType === 'patur';
const allowedTypes = () => (isPatur() ? TYPE_ORDER.filter(t => PATUR_TYPES.includes(t)) : TYPE_ORDER);

/* ---------- חישוב סכומים ---------- */
function calc(doc) {
  const t = TYPES[doc.type];
  const out = { lines: [], gross: 0, discount: 0, net: 0, vat: 0, total: 0, paid: 0, withholding: r2(num(doc.withholding)), rate: 0 };
  out.paid = r2((doc.payments || []).reduce((s, p) => s + num(p.amount), 0));

  if (!t.lines) {
    out.total = r2(out.paid + out.withholding);
    out.net = out.total;
    return out;
  }
  const patur = doc.biz ? doc.biz.bizType === 'patur' : isPatur();
  const rate = (doc.vatExempt || patur || !t.vat) ? 0 : num(doc.vatRate);
  out.rate = rate;

  out.lines = (doc.lines || []).map(l => r2(num(l.qty) * num(l.price) * (1 - num(l.disc) / 100)));
  out.gross = r2(out.lines.reduce((s, x) => s + x, 0));
  out.discount = r2(out.gross * num(doc.discPct) / 100);
  const after = r2(out.gross - out.discount);

  if (doc.inclVat && rate) {
    out.total = after;
    out.net = r2(after / (1 + rate / 100));
    out.vat = r2(out.total - out.net);
  } else {
    out.net = after;
    out.vat = r2(after * rate / 100);
    out.total = r2(out.net + out.vat);
  }
  return out;
}

/* ---------- מסמכים ---------- */
function docLabel(doc) { return TYPES[doc.type].name + ' ' + doc.number; }
const getDoc = id => DB.docs.find(d => d.id === id);
const children = id => DB.docs.filter(d => d.refId === id && d.status !== 'cancelled');

/* יתרה פתוחה לחשבונית: סכום החשבונית פחות קבלות וזיכויים שקושרו אליה */
function balance(doc) {
  if (!TYPES[doc.type].billable || doc.status === 'cancelled') return 0;
  if (doc.type === 'proforma' && children(doc.id).some(k => k.type === 'tax')) return 0;
  const paid = children(doc.id)
    .filter(c => c.type === 'receipt' || c.type === 'credit' || c.type === 'taxreceipt')
    .reduce((s, c) => s + c.totals.total, 0);
  return r2(doc.totals.total - paid);
}

function status(doc) {
  if (doc.status === 'cancelled') return 'cancelled';
  if (doc.status === 'converted') return 'converted';
  const t = TYPES[doc.type];
  if (t.billable) {
    const kids = children(doc.id);
    if (doc.type === 'proforma' && kids.some(k => k.type === 'tax')) return 'converted';
    const b = balance(doc);
    if (kids.some(k => k.type === 'credit') && b <= 0.009) return 'credited';
    if (b <= 0.009) return 'paid';
    if (b < doc.totals.total) return 'partial';
    return 'open';
  }
  if (doc.type === 'quote' && children(doc.id).length) return 'converted';
  if (doc.type === 'taxreceipt') {
    const credited = children(doc.id).filter(k => k.type === 'credit').reduce((s, k) => s + k.totals.total, 0);
    if (credited >= doc.totals.total - 0.009) return 'credited';
  }
  return 'issued';
}

function nextNumber(type) { return DB.settings.counters[type] || 1; }
const typeUsed = type => DB.docs.some(d => d.type === type);

function issueDoc(draft) {
  const s = DB.settings;
  const doc = JSON.parse(JSON.stringify(draft));
  doc.id = uid();
  doc.number = nextNumber(doc.type);
  doc.createdAt = new Date().toISOString();
  doc.printCount = 0;
  doc.status = 'issued';
  doc.biz = {
    bizName: s.bizName, bizType: s.bizType, taxId: s.taxId, address: s.address, phone: s.phone,
    email: s.email, website: s.website, logo: s.logo, bank: s.bank, footer: s.footer,
  };
  doc.totals = calc(doc);
  s.counters[doc.type] = doc.number + 1;
  DB.docs.push(doc);
  logEvent('issue', doc.id, docLabel(doc) + ' · ' + money(doc.totals.total));

  const src = doc.refId && getDoc(doc.refId);
  if (src && src.type === 'quote') src.status = 'converted';
  save();
  return doc;
}

/* ---------- יומן פעולות ---------- */
const LOG_KINDS = {
  issue: 'הפקת מסמך', print: 'הפקת מקור', copy: 'הפקת העתק', cancel: 'ביטול מסמך', send: 'שליחה ללקוח',
  backup: 'הורדת גיבוי', restore: 'שחזור מגיבוי', settings: 'עדכון הגדרות', seal: 'חתימת שלמות',
};
function logEvent(kind, docId, info) {
  DB.log.push({ at: new Date().toISOString(), kind, docId: docId || '', info: info || '' });
  if (SERVER) {
    // הפקה, הדפסה וביטול נרשמים בשרת עצמו
    if (['send', 'backup', 'settings'].includes(kind)) api('log', { kind, docId: docId || '', info: info || '' }).catch(() => {});
    return;
  }
  if (DB.log.length > 5000) DB.log = DB.log.slice(-5000);
}

/* ---------- שלמות מסמכים: שרשרת גיבוב SHA-256 ----------
   כל מסמך שהופק נחתם בגיבוב של תוכנו יחד עם הגיבוב של המסמך הקודם.
   שינוי של מסמך קיים, מחיקה או הכנסה של מסמך בדיעבד שוברים את השרשרת. */
const SEAL_FIELDS = ['id', 'type', 'number', 'date', 'due', 'customer', 'lines', 'discPct', 'inclVat', 'vatExempt',
  'exemptReason', 'vatRate', 'payments', 'withholding', 'allocation', 'notes', 'refId', 'createdAt', 'biz', 'totals'];

function canonical(v) {
  if (Array.isArray(v)) return '[' + v.map(canonical).join(',') + ']';
  if (v && typeof v === 'object') return '{' + Object.keys(v).sort().map(k => JSON.stringify(k) + ':' + canonical(v[k])).join(',') + '}';
  return JSON.stringify(v === undefined ? null : v);
}

async function sha256(text) {
  const buf = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
  return Array.from(new Uint8Array(buf)).map(b => b.toString(16).padStart(2, '0')).join('');
}

function docPayload(doc) {
  const o = {};
  SEAL_FIELDS.forEach(k => { o[k] = doc[k]; });
  return canonical(o);
}

async function sealDoc(doc) {
  if (!(window.crypto && crypto.subtle)) return;
  const sealed = DB.docs.filter(d => d.hash && d.id !== doc.id);
  const prev = sealed.length ? sealed[sealed.length - 1].hash : '0';
  doc.prevHash = prev;
  doc.hash = await sha256(prev + '|' + docPayload(doc));
  save();
}

/* מחזיר רשימת בעיות; רשימה ריקה = השרשרת תקינה */
async function verifyChain() {
  if (!(window.crypto && crypto.subtle)) return ['הדפדפן אינו תומך בבדיקת שלמות (נדרש HTTPS).'];
  const problems = [];
  let prev = '0';
  for (const d of DB.docs) {
    if (!d.hash) { problems.push(docLabel(d) + ': לא נחתם'); continue; }
    if (d.prevHash !== prev) problems.push(docLabel(d) + ': רצף השרשרת נשבר (מסמך נמחק או הוכנס בדיעבד)');
    const h = await sha256(d.prevHash + '|' + docPayload(d));
    if (h !== d.hash) problems.push(docLabel(d) + ': תוכן המסמך שונה לאחר ההפקה');
    prev = d.hash;
  }
  const seen = {};
  DB.docs.forEach(d => {
    const k = d.type + ':' + d.number;
    if (seen[k]) problems.push(docLabel(d) + ': מספר כפול');
    seen[k] = 1;
  });
  return problems;
}

/* ---------- לקוחות ---------- */
function upsertCustomer(c) {
  const name = (c.name || '').trim();
  if (!name) return null;
  let found = DB.customers.find(x => (c.id && x.id === c.id) || (x.name.trim() === name && (x.taxId || '') === (c.taxId || '')));
  if (found) Object.assign(found, c, { id: found.id });
  else { found = Object.assign({ id: uid() }, c); DB.customers.push(found); }
  if (found.consent && !found.consentDate) found.consentDate = today();
  if (!found.consent) found.consentDate = '';
  save();
  return found;
}
