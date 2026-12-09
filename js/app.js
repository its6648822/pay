/* ממשק המשתמש: ניתוב, מסכים, טופס מסמך, תצוגה והדפסה */
'use strict';
{
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
  const view = $('#view');
  let draft = null;

  /* ---------- הודעות וחלונות ---------- */
  function toast(msg, kind = '') {
    const t = $('#toast');
    t.textContent = msg;
    t.className = 'show ' + kind;
    clearTimeout(toast.tm);
    toast.tm = setTimeout(() => { t.className = ''; }, 3200);
  }

  function modal(html, mount) {
    const m = $('#modal');
    $('#modal-body').innerHTML = html;
    m.hidden = false;
    document.body.classList.add('modal-open');
    const first = $('#modal-body input, #modal-body select, #modal-body textarea, #modal-body button');
    if (first) first.focus();
    if (mount) mount($('#modal-body'));
  }
  function closeModal() {
    $('#modal').hidden = true;
    document.body.classList.remove('modal-open');
  }
  $('#modal').addEventListener('click', e => { if (e.target.id === 'modal' || e.target.closest('[data-close]')) closeModal(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && !$('#modal').hidden) closeModal(); });

  function confirmBox(title, text, okLabel, onOk, danger) {
    modal(`<h2>${esc(title)}</h2><p>${text}</p>
      <div class="actions"><button class="btn ${danger ? 'danger' : 'primary'}" id="ok">${esc(okLabel)}</button>
      <button class="btn ghost" data-close>ביטול</button></div>`, body => {
      $('#ok', body).onclick = () => { closeModal(); onOk(); };
    });
  }

  const badge = st => `<span class="badge st-${st}">${STATUS[st]}</span>`;
  const empty = (text, action = '') => `<div class="empty"><p>${text}</p>${action}</div>`;

  function download(name, content, mime) {
    const blob = new Blob([content], { type: mime });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = name;
    document.body.appendChild(a);
    a.click();
    setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 500);
  }

  function csv(rows) {
    const cell = v => {
      const s = String(v == null ? '' : v);
      return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
    };
    return '﻿' + rows.map(r => r.map(cell).join(',')).join('\r\n');
  }

  /* ---------- ניתוב ---------- */
  function route() {
    if (document.body.classList.contains('server') && !SERVER) return;
    closeModal();
    const [name, a, b] = (location.hash.slice(1) || 'dashboard').split('/');
    $$('.nav a').forEach(x => x.classList.toggle('on', x.dataset.nav === (name === 'doc' || name === 'new' ? 'docs' : name === 'customer' ? 'customers' : name === 'openformat' ? 'reports' : name)));
    window.scrollTo(0, 0);
    const views = { dashboard, docs: docsList, new: () => newDoc(a, b), doc: () => docView(a), customers, customer: () => customerView(a), items, reports, settings, admin: () => adminView(a), openformat: () => openFormat(a) };
    (views[name] || dashboard)();
  }
  window.addEventListener('hashchange', route);

  function needSetup() {
    const s = DB.settings;
    return !s.bizName.trim() || !s.taxId.trim() || !s.address.trim() || !s.phone.trim();
  }

  function backupDue() {
    if (!DB.docs.length) return false;
    const last = DB.settings.lastBackup;
    return !last || last < addDays(today(), -7);
  }

  /* ---------- לוח בקרה ---------- */
  function monthIncome(y, m) {
    const key = y + '-' + pad(m);
    return DB.docs.filter(d => d.date.startsWith(key) && d.status !== 'cancelled').reduce((s, d) => {
      if (isPatur()) return d.type === 'receipt' ? s + d.totals.total : s;
      if (d.type === 'tax' || d.type === 'taxreceipt') return s + d.totals.net;
      if (d.type === 'credit') return s - d.totals.net;
      return s;
    }, 0);
  }

  function dashboard() {
    const s = DB.settings;
    const now = new Date();
    const months = [];
    for (let i = 11; i >= 0; i--) {
      const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
      months.push({ label: d.toLocaleDateString('he-IL', { month: 'short' }), v: monthIncome(d.getFullYear(), d.getMonth() + 1) });
    }
    const max = Math.max(1, ...months.map(m => m.v));
    const cur = months[11].v, prev = months[10].v;
    const key = toISO(now).slice(0, 7);
    const monthDocs = DB.docs.filter(d => d.date.startsWith(key));
    const vat = monthDocs.reduce((t, d) => t + (d.type === 'credit' ? -d.totals.vat : (d.type === 'tax' || d.type === 'taxreceipt') ? d.totals.vat : 0), 0);
    const collected = monthDocs.reduce((t, d) => t + (d.type === 'receipt' || d.type === 'taxreceipt' ? d.totals.paid + d.totals.withholding : 0), 0);
    const open = DB.docs.filter(d => d.type === 'tax').reduce((t, d) => t + Math.max(0, balance(d)), 0);
    const recent = DB.docs.slice().sort((a, b) => b.createdAt.localeCompare(a.createdAt)).slice(0, 8);
    const diff = prev ? Math.round((cur - prev) / prev * 100) : null;

    view.innerHTML = `
      ${SERVER && !DB.docs.length && localLeftovers() ? `<div class="setup warnband"><div><h2>נמצאו מסמכים שנשמרו בדפדפן</h2><p>בדפדפן הזה שמורים ${localLeftovers().docs.length} מסמכים מהגרסה הקודמת. אפשר להעביר אותם לשרת עם המספור המקורי. הייבוא אפשרי רק לפני הפקת המסמך הראשון בשרת.</p></div><button class="btn dark" id="impl">העברה לשרת</button></div>` : ''}
      ${!SERVER && backupDue() ? `<div class="setup warnband"><div><h2>הגיע הזמן לגיבוי</h2><p>${DB.settings.lastBackup ? 'הגיבוי האחרון: ' + fmtDate(DB.settings.lastBackup) + '.' : 'עדיין לא הורד גיבוי.'} את המסמכים חובה לשמור 7 שנים מתום שנת המס, והנתונים נמצאים רק בדפדפן הזה.</p></div><a class="btn dark" href="#settings">להורדת גיבוי</a></div>` : ''}
      ${needSetup() ? `<div class="setup"><div><h2>ברוכים הבאים</h2><p>לפני הפקת המסמך הראשון יש למלא את פרטי החובה של העסק: שם, מספר עוסק או ח.פ., כתובת וטלפון. הפרטים יופיעו בכל מסמך.</p></div><a class="btn dark" href="#settings">להגדרות העסק</a></div>` : ''}
      <section class="hero">
        <div class="hero-num">
          <span class="lbl">${isPatur() ? 'תקבולים' : 'הכנסות לפני מע"מ'} החודש</span>
          <strong>${money(cur)}</strong>
          <span class="chg">${diff == null ? 'אין נתונים לחודש הקודם' : (diff >= 0 ? '▲ ' : '▼ ') + Math.abs(diff) + '% לעומת החודש הקודם'}</span>
        </div>
        <div class="bars" role="img" aria-label="הכנסות ב-12 החודשים האחרונים">
          ${months.map(m => `<div class="bar" title="${esc(m.label)}: ${money(m.v)}"><i style="height:${Math.max(2, m.v / max * 100)}%"></i><span>${esc(m.label)}</span></div>`).join('')}
        </div>
      </section>
      <section class="kpis">
        ${isPatur() ? '' : `<div><span>מע"מ עסקאות החודש</span><b>${money(vat)}</b></div>`}
        <div><span>נגבה החודש</span><b>${money(collected)}</b></div>
        <div><span>חשבוניות פתוחות לגבייה</span><b>${money(open)}</b></div>
        <div><span>מסמכים החודש</span><b>${monthDocs.length}</b></div>
      </section>
      <section class="band">
        <h2>מסמך חדש</h2>
        <div class="quick">
          ${allowedTypes().map(t => `<a href="#new/${t}" class="q q-${t}"><b>${TYPES[t].name}</b><small>${TYPES[t].code ? 'קוד ' + TYPES[t].code + ' · ' : ''}הבא: ${nextNumber(t)}</small></a>`).join('')}
        </div>
      </section>
      <section class="band">
        <div class="row-head"><h2>מסמכים אחרונים</h2><a href="#docs">לכל המסמכים</a></div>
        ${recent.length ? docTable(recent) : empty('עדיין לא הופקו מסמכים.', `<a class="btn primary" href="#new/${allowedTypes()[0]}">הפקת מסמך ראשון</a>`)}
      </section>`;
    if (s.bizName) document.title = 'חשבוניות · ' + s.bizName;
    if ($('#impl')) $('#impl').onclick = () => confirmBox('העברת נתונים לשרת', 'כל המסמכים, הלקוחות וההגדרות מהדפדפן יועברו לשרת.', 'העברה', async () => {
      try {
        const r = await api('import', localLeftovers());
        await loadServerState();
        toast(r.imported + ' מסמכים הועברו לשרת', 'ok');
        dashboard();
      } catch (e) { toast(e.message, 'err'); }
    });
  }

  /* רשימת מסמכים: שורה אחת לכל מסמך. לחיצה פותחת את דף המסמך */
  function docTable(list) {
    return `<div class="scroll"><table class="list doclist">
      <thead><tr><th>מסמך</th><th>לקוח</th><th class="n">סכום</th><th>סטטוס</th></tr></thead>
      <tbody>${list.map(d => `<tr class="link" data-href="#doc/${d.id}">
          <td class="dl-doc"><a href="#doc/${d.id}">${TYPES[d.type].name} <b>${d.number}</b></a></td>
          <td class="dl-cust">${esc(d.customer.name)}</td>
          <td class="dl-sum n nw">${TYPES[d.type].negative ? '−' : ''}${money(d.totals.total)}</td>
          <td class="dl-st">${badge(status(d))}</td></tr>`).join('')}</tbody></table></div>`;
  }
  view.addEventListener('click', e => {
    const tr = e.target.closest('tr.link');
    if (tr && !e.target.closest('a,button')) location.hash = tr.dataset.href;
  });

  /* ---------- רשימת מסמכים ---------- */
  const filt = { type: '', status: '', q: '', from: '', to: '' };
  function docsList() {
    view.innerHTML = `
      <section class="band">
        <div class="row-head"><h1>מסמכים</h1>
          <div class="btns"><a class="btn primary" href="#new/${allowedTypes()[0]}">מסמך חדש</a></div></div>
        <div class="filters">
          <label>חיפוש<input id="fq" type="search" placeholder="לקוח, מספר או תיאור" value="${esc(filt.q)}"></label>
          <label>סוג<select id="ft"><option value="">הכול</option>${TYPE_ORDER.map(t => `<option value="${t}" ${filt.type === t ? 'selected' : ''}>${TYPES[t].name}</option>`).join('')}</select></label>
          <label>סטטוס<select id="fs"><option value="">הכול</option>${Object.keys(STATUS).map(k => `<option value="${k}" ${filt.status === k ? 'selected' : ''}>${STATUS[k]}</option>`).join('')}</select></label>
          <label>מתאריך<input id="ff" type="date" value="${filt.from}"></label>
          <label>עד תאריך<input id="fto" type="date" value="${filt.to}"></label>
        </div>
        <div id="dl"></div>
      </section>`;
    const draw = () => {
      const list = filtered();
      $('#dl').innerHTML = list.length
        ? `<p class="muted">${list.length} מסמכים · סה"כ ${money(list.reduce((s, d) => s + (TYPES[d.type].negative ? -1 : 1) * d.totals.total, 0))}</p>` + docTable(list)
        : empty(DB.docs.length ? 'אין מסמכים שתואמים לסינון.' : 'עדיין לא הופקו מסמכים.');
    };
    const bind = (id, k) => $(id).addEventListener('input', e => { filt[k] = e.target.value; draw(); });
    bind('#fq', 'q'); bind('#ft', 'type'); bind('#fs', 'status'); bind('#ff', 'from'); bind('#fto', 'to');
    draw();
  }

  function filtered() {
    const q = filt.q.trim().toLowerCase();
    return DB.docs.filter(d => {
      if (filt.type && d.type !== filt.type) return false;
      if (filt.status && status(d) !== filt.status) return false;
      if (filt.from && d.date < filt.from) return false;
      if (filt.to && d.date > filt.to) return false;
      if (q) {
        const hay = [d.number, d.customer.name, d.customer.taxId, d.notes, ...(d.lines || []).map(l => l.desc)].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    }).sort((a, b) => b.date.localeCompare(a.date) || b.createdAt.localeCompare(a.createdAt));
  }

  function docRows(list) {
    return [['סוג מסמך', 'קוד', 'מספר', 'תאריך', 'לקוח', 'מס\' עוסק/ת.ז. לקוח', 'לפני מע"מ', 'מע"מ', 'סה"כ', 'שולם', 'ניכוי במקור', 'מספר הקצאה', 'סטטוס', 'יתרה']]
      .concat(list.map(d => {
        const sg = TYPES[d.type].negative ? -1 : 1;
        return [TYPES[d.type].name, TYPES[d.type].code || '', d.number, fmtDate(d.date), d.customer.name, d.customer.taxId,
          sg * d.totals.net, sg * d.totals.vat, sg * d.totals.total, d.totals.paid, d.totals.withholding, d.allocation || '', STATUS[status(d)], balance(d) || ''];
      }));
  }

  /* ---------- טופס מסמך חדש ---------- */
  function blankLine() { return { desc: '', qty: 1, price: '', disc: '' }; }
  function blankPay(amount) { return { method: 'transfer', date: today(), amount: amount || '' }; }

  function newDraft(type, arg) {
    const s = DB.settings;
    const t = TYPES[type];
    const d = {
      type, date: today(), due: t.due ? addDays(today(), type === 'quote' ? 30 : num(s.payDays)) : '',
      customer: { name: '', taxId: '', address: '', phone: '', email: '', kind: 'business', consent: false },
      lines: t.lines ? [blankLine()] : [], discPct: '', inclVat: false, vatExempt: false, exemptReason: '',
      vatRate: s.vatRate, payments: t.pay ? [blankPay()] : [], withholding: '', allocation: '',
      notes: s.defaultNotes || '', refId: '', saveCustomer: true,
    };
    if (arg && arg.startsWith('c:')) {
      const c = DB.customers.find(x => x.id === arg.slice(2));
      if (c) d.customer = pickCustomer(c);
    } else if (arg) {
      applyRef(d, arg);
    }
    return d;
  }

  const pickCustomer = c => ({ name: c.name || '', taxId: c.taxId || '', address: c.address || '', phone: c.phone || '', email: c.email || '', kind: c.kind || 'business', consent: !!c.consent });

  function applyRef(d, id) {
    const src = getDoc(id);
    d.refId = src ? id : '';
    if (!src) return;
    d.customer = Object.assign({}, src.customer);
    const t = TYPES[d.type];
    if (t.lines && src.lines && src.lines.length) {
      d.lines = JSON.parse(JSON.stringify(src.lines));
      d.discPct = src.discPct; d.inclVat = src.inclVat; d.vatExempt = src.vatExempt; d.exemptReason = src.exemptReason;
    }
    if (t.pay) {
      const due = TYPES[src.type].billable ? balance(src) : src.totals.total;
      d.payments = [blankPay(due > 0 ? due : '')];
    }
    if (d.type === 'credit') d.notes = 'זיכוי בגין ' + docLabel(src) + ' מתאריך ' + fmtDate(src.date);
  }

  /* מסמכים שאפשר לקשר אליהם לפי סוג המסמך החדש */
  function refOptions(type) {
    const ok = {
      receipt: d => TYPES[d.type].billable && balance(d) > 0.009,
      credit: d => (d.type === 'tax' || d.type === 'taxreceipt') && status(d) !== 'credited',
      tax: d => ['quote', 'proforma', 'delivery'].includes(d.type) && !['cancelled', 'converted', 'paid'].includes(status(d)),
      taxreceipt: d => ['quote', 'proforma', 'delivery'].includes(d.type) && !['cancelled', 'converted', 'paid'].includes(status(d)),
      proforma: d => ['quote', 'delivery'].includes(d.type) && !['cancelled', 'converted'].includes(status(d)),
      delivery: d => d.type === 'quote' && !['cancelled', 'converted'].includes(status(d)),
      quote: () => false,
    }[type];
    return DB.docs.filter(ok).sort((a, b) => b.date.localeCompare(a.date));
  }

  function newDoc(type, arg) {
    if (!TYPES[type] || !allowedTypes().includes(type)) type = allowedTypes()[0];
    if (needSetup()) {
      view.innerHTML = `<section class="band">${empty('כדי להפיק מסמכים צריך קודם למלא את פרטי החובה של העסק: שם, מספר עוסק / ח.פ., כתובת וטלפון.', '<a class="btn primary" href="#settings">להגדרות העסק</a>')}</section>`;
      return;
    }
    draft = newDraft(type, arg);
    renderForm();
  }

  function renderForm() {
    const d = draft, t = TYPES[d.type];
    const refs = refOptions(d.type);
    const refLabel = { receipt: 'תשלום עבור מסמך', credit: 'חשבונית שמזוכה', tax: 'על בסיס מסמך', taxreceipt: 'על בסיס מסמך', proforma: 'על בסיס מסמך', delivery: 'על בסיס הצעת מחיר' }[d.type];
    const f = (id, label, val, type = 'text', extra = '') => `<label>${label}<input id="${id}" type="${type}" value="${esc(val)}" ${extra}></label>`;

    view.innerHTML = `
    <section class="editor">
      <form class="form" id="docform" novalidate>
        <div class="row-head"><h1>${t.name} חדשה</h1><span class="muted">מספר: ${nextNumber(d.type)}</span></div>
        <div class="tabs" role="tablist">${allowedTypes().map(x => `<button type="button" role="tab" aria-selected="${x === d.type}" data-type="${x}">${TYPES[x].name}</button>`).join('')}</div>

        ${refLabel ? `<fieldset><legend>קישור למסמך קודם</legend>
          <label>${refLabel}<select id="f_ref"><option value="">ללא</option>${refs.map(r => `<option value="${r.id}" ${r.id === d.refId ? 'selected' : ''}>${esc(docLabel(r))} · ${esc(r.customer.name)} · ${money(TYPES[r.type].billable ? balance(r) || r.totals.total : r.totals.total)}</option>`).join('')}</select></label>
          ${refs.length ? '' : '<p class="muted small">אין מסמכים מתאימים לקישור.</p>'}
        </fieldset>` : ''}

        <fieldset><legend>${d.type === 'receipt' ? 'התקבל מאת' : 'לקוח'}</legend>
          <div class="grid2">
            ${f('c_name', 'שם הלקוח *', d.customer.name, 'text', 'list="custlist" autocomplete="off"')}
            ${f('c_taxId', d.customer.kind === 'private' ? 'ת.ז. (רשות)' : 'מספר עוסק / ח.פ. *', d.customer.taxId, 'text', 'inputmode="numeric"')}
            ${f('c_address', 'כתובת', d.customer.address)}
            ${f('c_phone', 'טלפון', d.customer.phone, 'tel')}
            ${f('c_email', 'דוא"ל', d.customer.email, 'email')}
            <label>סוג הלקוח<select id="c_kind"><option value="business" ${d.customer.kind !== 'private' ? 'selected' : ''}>עסק: עוסק מורשה / חברה</option><option value="private" ${d.customer.kind === 'private' ? 'selected' : ''}>לקוח פרטי</option></select></label>
            <label class="check"><input id="c_consent" type="checkbox" ${d.customer.consent ? 'checked' : ''}> הלקוח הסכים לקבל מסמכים ממוחשבים</label>
            <label class="check"><input id="c_save" type="checkbox" ${d.saveCustomer ? 'checked' : ''}> שמירה בכרטיס הלקוחות</label>
          </div>
          <datalist id="custlist">${DB.customers.map(c => `<option value="${esc(c.name)}">`).join('')}</datalist>
        </fieldset>

        <fieldset><legend>פרטי המסמך</legend>
          <div class="grid2">
            ${f('f_date', 'תאריך המסמך', d.date, 'date')}
            ${t.due ? f('f_due', t.due, d.due, 'date') : ''}
            ${t.invoice ? f('f_alloc', 'מספר הקצאה (רשות המסים)', d.allocation, 'text', 'inputmode="numeric" placeholder="נדרש בחשבונית מעל הסף"') : ''}
          </div>
        </fieldset>

        ${t.lines ? `<fieldset><legend>פריטים</legend>
          <div id="lines">${linesHTML()}</div>
          <button type="button" class="btn ghost sm" id="addline">+ הוספת שורה</button>
          <datalist id="itemlist">${DB.items.map(i => `<option value="${esc(i.name)}">`).join('')}</datalist>
          <div class="grid2 opts">
            ${f('f_disc', 'הנחה כללית (%)', d.discPct, 'number', 'min="0" max="100" step="any"')}
            ${isPatur() ? '' : f('f_vatrate', 'שיעור מע"מ (%)', d.vatRate, 'number', 'min="0" step="any"')}
            ${isPatur() ? '' : `<label class="check"><input id="f_incl" type="checkbox" ${d.inclVat ? 'checked' : ''}> המחירים כוללים מע"מ</label>
            <label class="check"><input id="f_exempt" type="checkbox" ${d.vatExempt ? 'checked' : ''}> עסקה פטורה ממע"מ</label>`}
            ${d.vatExempt && !isPatur() ? f('f_reason', 'סיבת הפטור', d.exemptReason, 'text', 'placeholder="למשל: ייצוא שירותים, אילת"') : ''}
          </div>
        </fieldset>` : ''}

        ${t.pay ? `<fieldset><legend>אמצעי תשלום</legend>
          <div id="pays">${paysHTML()}</div>
          <button type="button" class="btn ghost sm" id="addpay">+ הוספת אמצעי תשלום</button>
          <div class="grid2 opts">${f('f_wh', 'ניכוי מס במקור (₪)', d.withholding, 'number', 'min="0" step="0.01"')}</div>
        </fieldset>` : ''}

        <fieldset><legend>הערות</legend>
          <label class="sr" for="f_notes">הערות</label><textarea id="f_notes" rows="3" placeholder="יופיע בתחתית המסמך">${esc(d.notes)}</textarea>
        </fieldset>

        <div id="checks"></div>
        <div class="sticky-act">
          <div id="sum"></div>
          <button type="submit" class="btn primary lg">הפקת ${t.name}</button>
        </div>
      </form>
      <aside class="preview" aria-label="תצוגה מקדימה"><div class="pv-label">תצוגה מקדימה</div><div id="pv"></div></aside>
    </section>`;

    const form = $('#docform');
    form.addEventListener('input', onInput);
    form.addEventListener('change', onChange);
    form.addEventListener('submit', e => { e.preventDefault(); tryIssue(); });
    form.addEventListener('click', e => {
      const tab = e.target.closest('[data-type]');
      if (tab) {
        readForm();
        const keep = { customer: draft.customer, lines: draft.lines, notes: draft.notes, saveCustomer: draft.saveCustomer };
        draft = newDraft(tab.dataset.type);
        if (TYPES[draft.type].lines && keep.lines.length) draft.lines = keep.lines;
        Object.assign(draft, { customer: keep.customer, notes: keep.notes, saveCustomer: keep.saveCustomer });
        history.replaceState(null, '', '#new/' + draft.type);
        return renderForm();
      }
      if (e.target.id === 'addline') { readForm(); draft.lines.push(blankLine()); redrawLines(); $$('#lines .ln').pop().querySelector('input').focus(); }
      if (e.target.id === 'addpay') { readForm(); const rest = r2(calc(draft).total - calc(draft).paid - num(draft.withholding)); draft.payments.push(blankPay(TYPES[draft.type].lines && rest > 0 ? rest : '')); redrawPays(); }
      const rm = e.target.closest('[data-rm]');
      if (rm) {
        readForm();
        const [kind, i] = rm.dataset.rm.split(':');
        draft[kind].splice(+i, 1);
        if (kind === 'lines') redrawLines(); else redrawPays();
      }
    });
    refresh();
  }

  function linesHTML() {
    const c = calc(draft);
    return `<div class="ln head" aria-hidden="true"><span>תיאור</span><span>כמות</span><span>מחיר ליח'</span><span>הנחה %</span><span>סה"כ</span><span></span></div>` +
      draft.lines.map((l, i) => `<div class="ln">
        <input name="desc" aria-label="תיאור" placeholder="תיאור הפריט או השירות" list="itemlist" value="${esc(l.desc)}">
        <input name="qty" aria-label="כמות" type="number" step="any" min="0" value="${esc(l.qty)}">
        <input name="price" aria-label="מחיר ליחידה" type="number" step="any" placeholder="מחיר" value="${esc(l.price)}">
        <input name="disc" aria-label="הנחה באחוזים" type="number" step="any" min="0" max="100" placeholder="הנחה %" value="${esc(l.disc)}">
        <output class="n nw">${money(c.lines[i])}</output>
        <button type="button" class="x" data-rm="lines:${i}" aria-label="מחיקת שורה" ${draft.lines.length < 2 ? 'disabled' : ''}>×</button>
      </div>`).join('');
  }

  function paysHTML() {
    return draft.payments.map((p, i) => {
      const inp = (n, label, extra = '') => `<label>${label}<input name="${n}" value="${esc(p[n] || '')}" ${extra}></label>`;
      const extra = {
        check: inp('bank', 'בנק', 'inputmode="numeric"') + inp('branch', 'סניף', 'inputmode="numeric"') + inp('account', 'חשבון', 'inputmode="numeric"') + inp('checkNo', "מס' צ'ק", 'inputmode="numeric"'),
        credit: inp('cardType', 'סוג כרטיס', 'placeholder="ויזה, מאסטרקארד…"') + inp('card4', '4 ספרות אחרונות', 'inputmode="numeric" maxlength="4"') + inp('installments', 'מספר תשלומים', 'type="number" min="1"'),
        transfer: inp('bank', 'בנק') + inp('ref', 'אסמכתא'),
        app: inp('ref', 'אפליקציה ואסמכתא', 'placeholder="ביט, פייבוקס…"'),
        other: inp('ref', 'פירוט'),
        cash: '',
      }[p.method];
      return `<div class="py">
        <label>אמצעי<select name="method">${Object.keys(PAY_METHODS).map(k => `<option value="${k}" ${p.method === k ? 'selected' : ''}>${PAY_METHODS[k]}</option>`).join('')}</select></label>
        <label>${p.method === 'check' ? 'תאריך פירעון' : 'תאריך'}<input name="date" type="date" value="${esc(p.date)}"></label>
        <label>סכום (₪) *<input name="amount" type="number" step="0.01" min="0" value="${esc(p.amount)}"></label>
        ${extra}
        <button type="button" class="x" data-rm="payments:${i}" aria-label="מחיקת אמצעי תשלום" ${draft.payments.length < 2 ? 'disabled' : ''}>×</button>
      </div>`;
    }).join('');
  }

  function redrawLines() { $('#lines').innerHTML = linesHTML(); refresh(); }
  function redrawPays() { $('#pays').innerHTML = paysHTML(); refresh(); }

  function readForm() {
    const v = id => { const el = $('#' + id); return el ? (el.type === 'checkbox' ? el.checked : el.value) : undefined; };
    const d = draft;
    d.customer = { name: v('c_name').trim(), taxId: v('c_taxId').trim(), address: v('c_address').trim(), phone: v('c_phone').trim(), email: v('c_email').trim(), kind: v('c_kind'), consent: v('c_consent') };
    d.saveCustomer = v('c_save');
    d.date = v('f_date') || today();
    if ($('#f_due')) d.due = v('f_due');
    if ($('#f_alloc')) d.allocation = v('f_alloc').trim();
    if ($('#f_disc')) d.discPct = v('f_disc');
    if ($('#f_vatrate')) d.vatRate = v('f_vatrate');
    if ($('#f_incl')) d.inclVat = v('f_incl');
    if ($('#f_exempt')) d.vatExempt = v('f_exempt');
    if ($('#f_reason')) d.exemptReason = v('f_reason');
    if ($('#f_wh')) d.withholding = v('f_wh');
    d.notes = v('f_notes');
    if ($('#lines')) d.lines = $$('#lines .ln:not(.head)').map(r => ({ desc: $('[name=desc]', r).value, qty: $('[name=qty]', r).value, price: $('[name=price]', r).value, disc: $('[name=disc]', r).value }));
    if ($('#pays')) d.payments = $$('#pays .py').map(r => {
      const p = {};
      $$('input,select', r).forEach(i => { p[i.name] = i.value; });
      return p;
    });
  }

  function onInput() { readForm(); refresh(); }

  function onChange(e) {
    const el = e.target;
    if (el.id === 'f_ref') { readForm(); applyRef(draft, el.value); return renderForm(); }
    if (el.id === 'f_exempt' || el.id === 'c_kind') { readForm(); return renderForm(); }
    if (el.name === 'method') { readForm(); return redrawPays(); }
    if (el.id === 'c_name') {
      const c = DB.customers.find(x => x.name === el.value);
      if (c) { draft.customer = pickCustomer(c); return renderForm(); }
    }
    if (el.name === 'desc') {
      const it = DB.items.find(x => x.name === el.value);
      const row = el.closest('.ln');
      if (it && !num($('[name=price]', row).value)) { $('[name=price]', row).value = it.price; readForm(); redrawLines(); }
    }
  }

  function check(d) {
    const t = TYPES[d.type], c = calc(d), errs = [], warns = [];
    if (!d.customer.name) errs.push('יש להזין את שם הלקוח.');
    if (t.lines) {
      const good = d.lines.filter(l => l.desc.trim() && num(l.qty) > 0);
      if (!good.length) errs.push('יש להזין לפחות שורת פריט אחת עם תיאור וכמות.');
      if (d.lines.some(l => !l.desc.trim() && num(l.price))) errs.push('יש שורה עם מחיר וללא תיאור.');
      if (c.total <= 0 && t.fiscal) errs.push('סכום המסמך חייב להיות גדול מאפס.');
      if (d.vatExempt && !d.exemptReason.trim()) warns.push('מומלץ לציין את סיבת הפטור ממע"מ.');
    }
    if (t.pay) {
      if (!d.payments.length || c.paid <= 0) errs.push('יש להזין לפחות אמצעי תשלום אחד עם סכום.');
      if (d.payments.some(p => num(p.amount) <= 0)) errs.push('לכל אמצעי תשלום צריך סכום חיובי.');
      if (d.payments.some(p => p.method === 'check' && !String(p.checkNo || '').trim())) warns.push("חסר מספר צ'ק.");
      if (t.lines && Math.abs(c.paid + c.withholding - c.total) > 0.009)
        errs.push(`סכום התשלומים (${money(c.paid + c.withholding)}) צריך להיות שווה לסכום החשבונית (${money(c.total)}).`);
      if (d.type === 'receipt' && d.refId) {
        const src = getDoc(d.refId);
        if (src && c.total > balance(src) + 0.009) warns.push(`הסכום גבוה מהיתרה הפתוחה (${money(balance(src))}) של ${docLabel(src)}.`);
      }
    }
    const biz = d.customer.kind !== 'private';
    if (t.invoice) {
      const thr = num(DB.settings.allocThreshold);
      const needAlloc = thr && biz && c.net >= thr;
      if (biz && !d.customer.taxId) errs.push('לקוח עסקי: חובה לציין את מספר העוסק או הח.פ. שלו.');
      if (d.customer.taxId && !/^\d{5,9}$/.test(d.customer.taxId)) warns.push('מספר העוסק / ת.ז. של הלקוח אמור להכיל 5 עד 9 ספרות בלבד.');
      if (needAlloc && !d.allocation && d.type !== 'credit')
        errs.push(`עסקה בסך ${money(c.net)} לפני מע"מ ללקוח עסקי: חובה להזין מספר הקצאה מרשות המסים (סף: ${money(thr)}). בלעדיו הלקוח לא יוכל לקזז את המע"מ.`);
      if (needAlloc && !d.allocation && d.type === 'credit')
        warns.push('חשבונית זיכוי מעל סף ההקצאה ללקוח עסקי: ייתכן שנדרש עבורה מספר הקצאה.');
      if (d.allocation && !/^\d+$/.test(d.allocation)) errs.push('מספר ההקצאה יכול להכיל ספרות בלבד.');
      if (!biz && c.total > 5000 && !d.customer.taxId) warns.push('בחשבונית מס מעל 5,000 ₪ מומלץ לציין את מספר הזהות של הלקוח.');
    }
    if (t.fiscal && !d.customer.consent)
      warns.push('הלקוח לא אישר קבלת מסמכים ממוחשבים: יש למסור לו את המקור מודפס, או לקבל את הסכמתו (בחוזה, בהזמנה או במייל) ולסמן אותה.');
    if (d.type === 'credit' && !d.refId) warns.push('מומלץ לקשר את חשבונית הזיכוי לחשבונית המקורית.');
    const last = DB.docs.filter(x => x.type === d.type).sort((a, b) => b.date.localeCompare(a.date))[0];
    if (last && d.date < last.date && t.fiscal) warns.push(`תאריך המסמך מוקדם מתאריך ${docLabel(last)} (${fmtDate(last.date)}).`);
    if (d.date > addDays(today(), 0) && t.fiscal) warns.push('תאריך המסמך עתידי.');
    return { errs, warns, c };
  }

  function refresh() {
    const { errs, warns, c } = check(draft);
    $$('#lines .ln:not(.head) output').forEach((o, i) => { o.textContent = money(c.lines[i]); });
    $('#sum').innerHTML = `<span>סה"כ ${TYPES[draft.type].lines && c.rate ? 'כולל מע"מ' : ''}</span><b>${money(c.total)}</b>`;
    const items = (draft.tried ? errs : []).map(x => `<li class="err">${esc(x)}</li>`).concat(warns.map(x => `<li class="warn">${esc(x)}</li>`)).join('');
    $('#checks').innerHTML = items ? `<ul class="checks">${items}</ul>` : '';
    const preview = Object.assign({}, draft, { number: nextNumber(draft.type), totals: c, biz: null, lines: (draft.lines || []).filter(l => l.desc.trim() || num(l.price)) });
    preview.totals.lines = (draft.lines || []).map((l, i) => c.lines[i]).filter((x, i) => draft.lines[i].desc.trim() || num(draft.lines[i].price));
    $('#pv').innerHTML = paper(preview, 'טיוטה');
  }

  function tryIssue() {
    readForm();
    const { errs, c } = check(draft);
    if (errs.length) {
      draft.tried = true;
      refresh();
      toast('יש לתקן את השגיאות לפני ההפקה', 'err');
      $('#checks').scrollIntoView({ behavior: 'smooth', block: 'center' });
      return;
    }
    const t = TYPES[draft.type];
    confirmBox('הפקת ' + t.name + ' מס\' ' + nextNumber(draft.type),
      `ל${esc(draft.customer.name)} על סך <b>${money(c.total)}</b>.<br>${t.fiscal ? 'לאחר ההפקה לא ניתן לערוך או למחוק את המסמך. תיקון נעשה באמצעות חשבונית זיכוי.' : 'לאחר ההפקה לא ניתן לערוך את המסמך, אפשר רק לבטל אותו.'}`,
      'הפקה', async () => {
        const d = draft;
        d.lines = (d.lines || []).filter(l => l.desc.trim());
        if (d.saveCustomer) upsertCustomer(d.customer);
        delete d.saveCustomer;
        delete d.tried;
        if (!t.lines) d.lines = [];
        let doc;
        if (SERVER) {
          try {
            toast('מפיק…');
            const r = await api('issue', d);
            doc = r.doc;
            DB.docs.push(doc);
            DB.settings.counters = r.counters;
            const src = doc.refId && getDoc(doc.refId);
            if (src && src.type === 'quote') src.status = 'converted';
          } catch (e) {
            toast(e.message, 'err');
            return;
          }
        } else {
          doc = issueDoc(d);
          sealDoc(doc).catch(console.error);
        }
        draft = null;
        toast(docLabel(doc) + ' הופקה בהצלחה', 'ok');
        location.hash = '#doc/' + doc.id;
      });
  }

  /* ---------- המסמך עצמו (תצוגה והדפסה) ---------- */
  function paper(doc, label) {
    const t = TYPES[doc.type];
    const b = doc.biz || DB.settings;
    const c = doc.totals;
    const patur = b.bizType === 'patur';
    const ref = doc.refId && getDoc(doc.refId);
    const cust = doc.customer;
    const payDetail = p => {
      const parts = [];
      if (p.method === 'check') parts.push(p.bank && 'בנק ' + p.bank, p.branch && 'סניף ' + p.branch, p.account && 'חשבון ' + p.account, p.checkNo && "צ'ק " + p.checkNo);
      if (p.method === 'credit') parts.push(p.cardType, p.card4 && 'מסתיים ב-' + p.card4, num(p.installments) > 1 && p.installments + ' תשלומים');
      if (p.method === 'transfer') parts.push(p.bank && 'בנק ' + p.bank, p.ref && 'אסמכתא ' + p.ref);
      if (p.method === 'app' || p.method === 'other') parts.push(p.ref);
      return parts.filter(Boolean).join(' · ');
    };
    return `<article class="paper">
      <header class="p-head">
        <div class="p-biz">
          ${b.logo || (b.logoRef && LOGOS[b.logoRef]) ? `<img src="${esc(b.logo || LOGOS[b.logoRef])}" alt="" class="p-logo">` : ''}
          <div><h2>${esc(b.bizName) || 'שם העסק'}</h2>
          <p>${BIZ_TYPES[b.bizType] ? BIZ_TYPES[b.bizType].idLabel : ''} ${esc(b.taxId)}</p>
          <p>${[b.address, b.phone, b.email, b.website].filter(Boolean).map(esc).join(' · ')}</p></div>
        </div>
        <div class="p-title">
          <span class="p-label">${esc(label)}</span>
          <h1>${t.name}</h1>
          <p class="p-no">מס' ${esc(doc.number)}</p>
          <p>תאריך: ${fmtDate(doc.date)}</p>
          ${t.due && doc.due ? `<p>${t.due}: ${fmtDate(doc.due)}</p>` : ''}
        </div>
      </header>
      <section class="p-cust">
        <div><span>${doc.type === 'receipt' ? 'התקבל מאת' : 'לכבוד'}</span>
          <b>${esc(cust.name) || '—'}</b>
          ${cust.taxId ? `<p>${cust.kind === 'private' ? 'ת.ז.' : 'ע.מ. / ח.פ.'}: ${esc(cust.taxId)}</p>` : ''}
          ${cust.address ? `<p>${esc(cust.address)}</p>` : ''}
          ${cust.phone || cust.email ? `<p>${[cust.phone, cust.email].filter(Boolean).map(esc).join(' · ')}</p>` : ''}
        </div>
        <div class="p-meta">
          ${doc.allocation ? `<p>מספר הקצאה: <b>${esc(doc.allocation)}</b></p>` : ''}
          ${ref ? `<p>${doc.type === 'credit' ? 'זיכוי ל' : doc.type === 'receipt' ? 'תשלום עבור ' : 'על בסיס '}${esc(docLabel(ref))}</p>` : ''}
        </div>
      </section>
      ${t.lines ? `<table class="p-lines">
        <thead><tr><th>#</th><th>תיאור</th><th class="n">כמות</th><th class="n">מחיר ליח'</th><th class="n">הנחה</th><th class="n">סה"כ</th></tr></thead>
        <tbody>${(doc.lines || []).map((l, i) => `<tr><td>${i + 1}</td><td>${esc(l.desc)}</td><td class="n">${esc(num(l.qty))}</td><td class="n nw">${money(num(l.price))}</td><td class="n">${num(l.disc) ? esc(num(l.disc)) + '%' : ''}</td><td class="n nw">${money(c.lines[i])}</td></tr>`).join('') || '<tr><td colspan="6" class="muted">אין פריטים</td></tr>'}</tbody>
      </table>
      <div class="p-tot">
        ${c.discount ? `<p><span>סה"כ לפני הנחה</span><span>${money(c.gross)}</span></p><p><span>הנחה ${esc(num(doc.discPct))}%</span><span>−${money(c.discount)}</span></p>` : ''}
        ${patur ? '' : `<p><span>סה"כ לפני מע"מ</span><span>${money(c.net)}</span></p>
        <p><span>${c.rate ? 'מע"מ ' + esc(c.rate) + '%' : 'מע"מ'}</span><span>${c.rate ? money(c.vat) : 'פטור'}</span></p>`}
        <p class="grand"><span>${doc.type === 'credit' ? 'סה"כ לזיכוי' : t.pay ? 'סה"כ' : 'סה"כ לתשלום'}</span><span>${money(c.total)}</span></p>
        ${doc.vatExempt && doc.exemptReason && !patur ? `<p class="small">פטור ממע"מ: ${esc(doc.exemptReason)}</p>` : ''}
      </div>` : ''}
      ${t.pay ? `<h3 class="p-sub">פרטי התקבול</h3><table class="p-lines">
        <thead><tr><th>אמצעי תשלום</th><th>פרטים</th><th>תאריך</th><th class="n">סכום</th></tr></thead>
        <tbody>${(doc.payments || []).map(p => `<tr><td>${PAY_METHODS[p.method] || ''}</td><td>${esc(payDetail(p))}</td><td class="nw">${fmtDate(p.date)}</td><td class="n nw">${money(num(p.amount))}</td></tr>`).join('')}</tbody>
      </table>
      <div class="p-tot">
        ${c.withholding ? `<p><span>ניכוי מס במקור</span><span>${money(c.withholding)}</span></p>` : ''}
        <p class="grand"><span>סה"כ התקבל</span><span>${money(c.paid + c.withholding)}</span></p>
      </div>` : ''}
      ${doc.notes ? `<div class="p-notes"><h3>הערות</h3><p>${esc(doc.notes).replace(/\n/g, '<br>')}</p></div>` : ''}
      ${b.bank && (t.billable || doc.type === 'quote') ? `<div class="p-notes"><h3>פרטים לתשלום</h3><p>${esc(b.bank).replace(/\n/g, '<br>')}</p></div>` : ''}
      <footer class="p-foot">
        ${doc.type === 'proforma' ? '<p class="p-warn">מסמך זה אינו חשבונית מס</p>' : ''}
        ${doc.type === 'quote' ? '<p class="p-warn">הצעת מחיר זו אינה מהווה חשבונית</p>' : ''}
        ${b.footer ? `<p>${esc(b.footer)}</p>` : ''}
        <p>מסמך ממוחשב · ${esc(b.bizName)}${doc.createdAt ? ' · הופק ' + new Date(doc.createdAt).toLocaleString('he-IL') : ''}</p>
        ${doc.hash ? `<p>קוד אימות: <span class="p-hash" dir="ltr">${esc(doc.hash.slice(0, 16).toUpperCase().replace(/(.{4})(?!$)/g, '$1-'))}</span></p>` : ''}
      </footer>
    </article>`;
  }

  const nextLabel = d => (d.printCount ? 'העתק נאמן למקור' : 'מקור');

  function docView(id) {
    const d = getDoc(id);
    if (!d) { view.innerHTML = `<section class="band">${empty('המסמך לא נמצא.', '<a class="btn primary" href="#docs">לרשימת המסמכים</a>')}</section>`; return; }
    const t = TYPES[d.type], st = status(d), bal = balance(d);
    const kids = DB.docs.filter(x => x.refId === d.id);
    const ref = d.refId && getDoc(d.refId);
    const act = (type, label) => allowedTypes().includes(type) ? `<a class="btn ghost" href="#new/${type}/${d.id}">${label}</a>` : '';
    const live = st !== 'cancelled';
    let actions = '';
    if (live) {
      if (d.type === 'quote' && st !== 'converted') actions = act('tax', 'המרה לחשבונית מס') + act('taxreceipt', 'המרה לחשבונית מס/קבלה') + act('proforma', 'המרה לחשבונית עסקה') + act('delivery', 'הפקת תעודת משלוח');
      if (d.type === 'delivery') actions = act('tax', 'הפקת חשבונית מס') + act('taxreceipt', 'הפקת חשבונית מס/קבלה') + act('proforma', 'הפקת חשבונית עסקה');
      if (d.type === 'proforma' && st !== 'converted') actions = (bal > 0 ? act('taxreceipt', 'קיבלתי תשלום: חשבונית מס/קבלה') + act('tax', 'הפקת חשבונית מס') + act('receipt', 'הפקת קבלה') : '');
      if (d.type === 'tax') actions = (bal > 0 ? act('receipt', 'הפקת קבלה על תשלום') : '') + (st !== 'credited' ? act('credit', 'הפקת חשבונית זיכוי') : '');
      if (d.type === 'taxreceipt' && st !== 'credited') actions = act('credit', 'הפקת חשבונית זיכוי');
    }
    const canCancel = !t.fiscal && live && !kids.some(k => k.status !== 'cancelled');
    const mail = d.customer.email
      ? `mailto:${encodeURIComponent(d.customer.email)}?subject=${encodeURIComponent(docLabel(d) + ' מ' + d.biz.bizName)}&body=${encodeURIComponent('שלום ' + d.customer.name + ',\n\nמצורפת ' + docLabel(d) + ' מתאריך ' + fmtDate(d.date) + ' על סך ' + money(d.totals.total) + '.\n\nבברכה,\n' + d.biz.bizName)}`
      : '';
    const phone = (d.customer.phone || '').replace(/\D/g, '').replace(/^0/, '972');
    const wa = phone.length >= 11 ? 'https://wa.me/' + phone + '?text=' + encodeURIComponent('שלום ' + d.customer.name + ', מצורפת ' + docLabel(d) + ' על סך ' + money(d.totals.total) + '. ' + d.biz.bizName) : '';
    const events = DB.log.filter(e => e.docId === d.id);

    view.innerHTML = `
      <section class="docview">
        <div class="side no-print">
          <a href="#docs" class="back">→ לכל המסמכים</a>
          <h1>${t.name} ${d.number}</h1>
          <p>${badge(st)} ${bal > 0 ? `<span class="muted">יתרה לתשלום: <b>${money(bal)}</b></span>` : ''}</p>
          <div class="stack-btns">
            <button class="btn primary" id="print">הדפסה / שמירה כ-PDF (${nextLabel(d)})</button>
            ${d.printCount ? '' : '<button class="btn ghost" id="printcopy">הדפסת העתק בלבד</button>'}
            ${SERVER ? `<a class="btn ghost pdfdl" href="${API_URL}?a=pdf&id=${encodeURIComponent(d.id)}">הורדת PDF חתום (${nextLabel(d)})</a>` : ''}
            ${actions}
            <a class="btn ghost" href="#new/${d.type}/${d.id}" id="dup">שכפול למסמך חדש</a>
            ${mail ? `<a class="btn ghost send" href="${mail}">שליחה בדוא"ל</a>` : ''}
            ${wa ? `<a class="btn ghost send" href="${wa}" target="_blank" rel="noopener">שליחה בוואטסאפ</a>` : ''}
            ${t.fiscal && !d.customer.consent ? '<p class="note">הלקוח לא אישר קבלת מסמכים ממוחשבים. יש למסור לו את המקור מודפס.</p>' : ''}
            ${t.fiscal && (mail || wa) && d.customer.consent ? '<p class="muted small">שמרו את המסמך כ-PDF וצרפו אותו להודעה.</p>' : ''}
            ${canCancel ? '<button class="btn danger-ghost" id="cancel">ביטול המסמך</button>' : ''}
          </div>
          <dl class="facts">
            <dt>לקוח</dt><dd>${esc(d.customer.name)}</dd>
            <dt>סכום</dt><dd>${money(d.totals.total)}</dd>
            ${t.lines && d.totals.vat ? `<dt>מע"מ</dt><dd>${money(d.totals.vat)}</dd>` : ''}
            <dt>הודפס</dt><dd>${d.printCount ? d.printCount + ' פעמים' : 'טרם הודפס'}</dd>
            <dt>הופק</dt><dd>${new Date(d.createdAt).toLocaleString('he-IL')}</dd>
            ${ref ? `<dt>מסמך מקור</dt><dd><a href="#doc/${ref.id}">${esc(docLabel(ref))}</a></dd>` : ''}
            ${kids.length ? `<dt>מסמכים קשורים</dt><dd>${kids.map(k => `<a href="#doc/${k.id}">${esc(docLabel(k))}</a>`).join('<br>')}</dd>` : ''}
            ${d.allocation ? `<dt>מספר הקצאה</dt><dd>${esc(d.allocation)}</dd>` : ''}
            <dt>שלמות</dt><dd id="integ">בבדיקה…</dd>
          </dl>
          ${events.length ? `<details class="audit"><summary>יומן פעולות (${events.length})</summary><ul>${events.map(e => `<li><span class="nw">${new Date(e.at).toLocaleString('he-IL')}</span> ${esc(LOG_KINDS[e.kind] || LOG_KINDS_EXTRA[e.kind] || e.kind)}</li>`).join('')}</ul></details>` : ''}
          ${t.fiscal ? '<p class="muted small">מסמך חשבונאי שהופק אינו ניתן לעריכה או למחיקה. לתיקון יש להפיק חשבונית זיכוי.</p>' : ''}
        </div>
        <div class="sheet" id="sheet">${paper(d, nextLabel(d))}</div>
      </section>`;

    const doPrint = async (copyOnly) => {
      let label = copyOnly ? 'העתק' : nextLabel(d);
      if (SERVER) {
        try {
          const r = await api('print', { id: d.id, copy: copyOnly });
          label = r.label;
          d.printCount = r.printCount;
        } catch (e) { return toast(e.message, 'err'); }
      }
      $('#sheet').innerHTML = paper(d, label);
      const old = document.title;
      document.title = TYPES[d.type].name + ' ' + d.number + ' - ' + d.customer.name;
      try { window.print(); } catch (e) { toast('הדפסה אינה זמינה בדפדפן זה', 'err'); }
      document.title = old;
      if (!SERVER) {
        logEvent(!copyOnly && !d.printCount ? 'print' : 'copy', d.id, label);
        if (!copyOnly) d.printCount = (d.printCount || 0) + 1;
        save();
      }
      docView(id);
    };
    $('#print').onclick = () => doPrint(false);
    if ($('#printcopy')) $('#printcopy').onclick = () => doPrint(true);
    if ($('#dup')) $('#dup').onclick = e => {
      e.preventDefault();
      draft = newDraft(d.type);
      Object.assign(draft, { customer: Object.assign({}, d.customer), lines: JSON.parse(JSON.stringify(d.lines || [])), discPct: d.discPct, inclVat: d.inclVat, vatExempt: d.vatExempt, exemptReason: d.exemptReason, notes: d.notes });
      if (TYPES[d.type].pay) draft.payments = JSON.parse(JSON.stringify(d.payments)).map(p => Object.assign(p, { date: today() }));
      history.pushState(null, '', '#new/' + d.type);
      $$('.nav a').forEach(x => x.classList.toggle('on', x.dataset.nav === 'docs'));
      renderForm();
    };
    $$('.pdfdl').forEach(a => a.addEventListener('click', () => {
      setTimeout(() => loadServerState().then(() => { if (location.hash === '#doc/' + id) docView(id); }).catch(() => {}), 2000);
    }));
    $$('.send').forEach(a => a.addEventListener('click', () => { logEvent('send', d.id, a.textContent); save(); }));
    (async () => {
      const el = $('#integ');
      if (!el) return;
      if (SERVER) {
        try {
          const r = await api('verify&id=' + encodeURIComponent(d.id));
          el.innerHTML = r.ok ? '<span class="ok">✓ לא שונה מאז ההפקה</span>' : `<span class="bad">✗ ${esc(r.problems.join(' · '))}</span>`;
        } catch (e) { el.textContent = 'הבדיקה נכשלה'; }
        return;
      }
      if (!d.hash) { el.textContent = 'לא נחתם'; return; }
      try {
        const ok = (await sha256(d.prevHash + '|' + docPayload(d))) === d.hash;
        el.innerHTML = ok ? '<span class="ok">✓ לא שונה מאז ההפקה</span>' : '<span class="bad">✗ תוכן המסמך שונה!</span>';
      } catch (e) { el.textContent = 'לא ניתן לבדוק בדפדפן זה'; }
    })();
    if ($('#cancel')) $('#cancel').onclick = () => confirmBox('ביטול ' + docLabel(d), 'המסמך יסומן כמבוטל ויישאר ברשימה לצורך תיעוד. לא ניתן לבטל את הפעולה.', 'ביטול המסמך', () => {
      if (SERVER) {
        api('cancel', { id: d.id }).then(() => { d.status = 'cancelled'; toast('המסמך בוטל'); docView(id); }).catch(e => toast(e.message, 'err'));
        return;
      }
      d.status = 'cancelled'; logEvent('cancel', d.id, docLabel(d)); save(); toast('המסמך בוטל'); docView(id);
    }, true);
  }

  /* ---------- לקוחות ---------- */
  function custStats(c) {
    const docs = DB.docs.filter(d => d.customer.name === c.name && (d.customer.taxId || '') === (c.taxId || ''));
    return { docs, open: docs.reduce((s, d) => s + Math.max(0, balance(d)), 0) };
  }

  function customers() {
    view.innerHTML = `<section class="band">
      <div class="row-head"><h1>לקוחות</h1><button class="btn primary" id="addc">לקוח חדש</button></div>
      <label class="search">חיפוש<input id="cq" type="search" placeholder="שם, מספר עוסק, טלפון"></label>
      <div id="cl"></div></section>`;
    const draw = () => {
      const q = $('#cq').value.trim().toLowerCase();
      const list = DB.customers.filter(c => !q || [c.name, c.taxId, c.phone, c.email].join(' ').toLowerCase().includes(q)).sort((a, b) => a.name.localeCompare(b.name, 'he'));
      $('#cl').innerHTML = list.length ? `<div class="scroll"><table class="list doclist"><thead><tr><th>לקוח</th><th>ת.ז./ח.פ. · טלפון</th><th class="n">יתרה פתוחה</th><th class="n">מסמכים</th></tr></thead>
        <tbody>${list.map(c => { const s = custStats(c); return `<tr class="link" data-href="#customer/${c.id}">
          <td class="dl-doc"><a href="#customer/${c.id}"><b>${esc(c.name)}</b></a></td>
          <td class="dl-cust">${[c.taxId, c.phone].filter(Boolean).map(esc).join(' · ') || '—'}</td>
          <td class="dl-sum n nw">${s.open ? money(s.open) : '<span class="muted">—</span>'}</td>
          <td class="dl-st n">${s.docs.length === 1 ? 'מסמך אחד' : s.docs.length + ' מסמכים'}</td></tr>`; }).join('')}</tbody></table></div>`
        : empty(DB.customers.length ? 'לא נמצאו לקוחות.' : 'אין עדיין לקוחות. לקוחות נשמרים אוטומטית בעת הפקת מסמך, או שאפשר להוסיף ידנית.');
    };
    $('#cq').addEventListener('input', draw);
    $('#addc').onclick = () => editCustomer(null);
    draw();
  }

  function editCustomer(c) {
    const v = c || { name: '', taxId: '', address: '', phone: '', email: '', notes: '' };
    const used = c && custStats(c).docs.length;
    modal(`<h2>${c ? 'עריכת לקוח' : 'לקוח חדש'}</h2>
      <form id="cf" class="grid2" novalidate>
        <label>שם *<input name="name" value="${esc(v.name)}" ${used ? 'readonly' : ''} required></label>
        <label>ת.ז. / ח.פ. / עוסק<input name="taxId" value="${esc(v.taxId)}" ${used ? 'readonly' : ''} inputmode="numeric"></label>
        <label>כתובת<input name="address" value="${esc(v.address)}"></label>
        <label>טלפון<input name="phone" type="tel" value="${esc(v.phone)}"></label>
        <label>דוא"ל<input name="email" type="email" value="${esc(v.email)}"></label>
        <label>סוג הלקוח<select name="kind"><option value="business" ${v.kind !== 'private' ? 'selected' : ''}>עסק: עוסק מורשה / חברה</option><option value="private" ${v.kind === 'private' ? 'selected' : ''}>לקוח פרטי</option></select></label>
        <label class="check full"><input type="checkbox" name="consent" ${v.consent ? 'checked' : ''}> הלקוח הסכים לקבל מסמכים ממוחשבים${v.consentDate ? ' (מתאריך ' + fmtDate(v.consentDate) + ')' : ''}</label>
        <label class="full">אופן קבלת ההסכמה<input name="consentHow" value="${esc(v.consentHow || '')}" placeholder="למשל: סעיף בחוזה, אישור במייל מתאריך…"></label>
        <label class="full">הערות<textarea name="notes" rows="2">${esc(v.notes || '')}</textarea></label>
        ${used ? '<p class="muted small full">שם ומספר הלקוח נעולים כי כבר הופקו לו מסמכים.</p>' : ''}
        <div class="actions full"><button class="btn primary">שמירה</button>${c && !used ? '<button type="button" class="btn danger-ghost" id="delc">מחיקה</button>' : ''}<button type="button" class="btn ghost" data-close>ביטול</button></div>
      </form>`, body => {
      $('#cf', body).onsubmit = e => {
        e.preventDefault();
        const data = Object.fromEntries(new FormData(e.target).entries());
        if (!data.name.trim()) return toast('יש להזין שם', 'err');
        data.consent = !!data.consent;
        if (c) { Object.assign(c, data); if (c.consent && !c.consentDate) c.consentDate = today(); if (!c.consent) c.consentDate = ''; save(); } else upsertCustomer(data);
        closeModal(); toast('הלקוח נשמר', 'ok'); route();
      };
      if ($('#delc', body)) $('#delc', body).onclick = () => {
        DB.customers = DB.customers.filter(x => x.id !== c.id); save(); closeModal(); toast('הלקוח נמחק'); location.hash = '#customers';
      };
    });
  }

  function customerView(id) {
    const c = DB.customers.find(x => x.id === id);
    if (!c) { location.hash = '#customers'; return; }
    const s = custStats(c);
    const total = s.docs.filter(d => TYPES[d.type].invoice && d.status !== 'cancelled').reduce((t, d) => t + (TYPES[d.type].negative ? -1 : 1) * d.totals.total, 0);
    view.innerHTML = `<section class="band">
      <a href="#customers" class="back">→ לכל הלקוחות</a>
      <div class="row-head"><h1>${esc(c.name)}</h1><div class="btns"><button class="btn ghost" id="edc">עריכה</button><a class="btn primary" href="#new/${allowedTypes()[0]}/c:${c.id}">מסמך חדש ללקוח</a></div></div>
      <p class="muted">${[c.taxId && 'ת.ז./ח.פ. ' + c.taxId, c.address, c.phone, c.email].filter(Boolean).map(esc).join(' · ')}</p>
      ${c.notes ? `<p>${esc(c.notes)}</p>` : ''}
      <div class="kpis inline"><div><span>מחזור חשבוניות</span><b>${money(total)}</b></div><div><span>יתרה פתוחה</span><b>${money(s.open)}</b></div><div><span>מסמכים</span><b>${s.docs.length}</b></div></div>
      ${s.docs.length ? docTable(s.docs.slice().sort((a, b) => b.date.localeCompare(a.date))) : empty('לא הופקו מסמכים ללקוח זה.')}
    </section>`;
    $('#edc').onclick = () => editCustomer(c);
  }

  /* ---------- פריטים ---------- */
  function items() {
    view.innerHTML = `<section class="band">
      <div class="row-head"><h1>פריטים ושירותים</h1><button class="btn primary" id="addi">פריט חדש</button></div>
      <p class="muted">פריטים שמורים מופיעים כהשלמה אוטומטית בשורות המסמך וממלאים את המחיר.</p>
      ${DB.items.length ? `<div class="scroll"><table class="list stack"><thead><tr><th>שם</th><th>תיאור</th><th class="n">מחיר</th><th></th></tr></thead>
      <tbody>${DB.items.map(i => `<tr><td>${esc(i.name)}</td><td>${esc(i.note)}</td><td class="n nw">${money(i.price)}</td><td class="n"><button class="btn ghost sm" data-ei="${i.id}">עריכה</button></td></tr>`).join('')}</tbody></table></div>`
      : empty('אין עדיין פריטים שמורים.')}
    </section>`;
    $('#addi').onclick = () => editItem(null);
    $$('[data-ei]').forEach(b => { b.onclick = () => editItem(DB.items.find(i => i.id === b.dataset.ei)); });
  }

  function editItem(it) {
    const v = it || { name: '', price: '', note: '' };
    modal(`<h2>${it ? 'עריכת פריט' : 'פריט חדש'}</h2>
      <form id="if" class="grid2" novalidate>
        <label class="full">שם הפריט *<input name="name" value="${esc(v.name)}"></label>
        <label>מחיר ליחידה (₪)<input name="price" type="number" step="any" value="${esc(v.price)}"></label>
        <label>תיאור פנימי<input name="note" value="${esc(v.note)}"></label>
        <div class="actions full"><button class="btn primary">שמירה</button>${it ? '<button type="button" class="btn danger-ghost" id="deli">מחיקה</button>' : ''}<button type="button" class="btn ghost" data-close>ביטול</button></div>
      </form>`, body => {
      $('#if', body).onsubmit = e => {
        e.preventDefault();
        const data = Object.fromEntries(new FormData(e.target).entries());
        if (!data.name.trim()) return toast('יש להזין שם', 'err');
        data.price = num(data.price);
        if (it) Object.assign(it, data); else DB.items.push(Object.assign({ id: uid() }, data));
        save(); closeModal(); toast('הפריט נשמר', 'ok'); items();
      };
      if ($('#deli', body)) $('#deli', body).onclick = () => { DB.items = DB.items.filter(x => x.id !== it.id); save(); closeModal(); items(); };
    });
  }

  /* ---------- דוחות ---------- */
  const rep = { from: '', to: '' };
  function periods() {
    const n = new Date(), y = n.getFullYear(), m = n.getMonth();
    const range = (a, b) => [toISO(a), toISO(b)];
    const bi = Math.floor(m / 2) * 2;
    return {
      'החודש': range(new Date(y, m, 1), new Date(y, m + 1, 0)),
      'החודש הקודם': range(new Date(y, m - 1, 1), new Date(y, m, 0)),
      'תקופת מע"מ נוכחית': range(new Date(y, bi, 1), new Date(y, bi + 2, 0)),
      'תקופת מע"מ קודמת': range(new Date(y, bi - 2, 1), new Date(y, bi, 0)),
      'השנה': range(new Date(y, 0, 1), new Date(y, 11, 31)),
      'השנה הקודמת': range(new Date(y - 1, 0, 1), new Date(y - 1, 11, 31)),
    };
  }

  function reports() {
    const P = periods();
    if (!rep.from) [rep.from, rep.to] = P['תקופת מע"מ נוכחית'];
    const list = DB.docs.filter(d => d.date >= rep.from && d.date <= rep.to && d.status !== 'cancelled');
    const inv = list.filter(d => TYPES[d.type].invoice);
    const sg = d => (TYPES[d.type].negative ? -1 : 1);
    const taxable = inv.filter(d => d.totals.rate > 0).reduce((s, d) => s + sg(d) * d.totals.net, 0);
    const exempt = inv.filter(d => !d.totals.rate).reduce((s, d) => s + sg(d) * d.totals.net, 0);
    const vat = inv.reduce((s, d) => s + sg(d) * d.totals.vat, 0);
    const pays = {};
    let wh = 0;
    list.filter(d => TYPES[d.type].pay).forEach(d => {
      d.payments.forEach(p => { pays[p.method] = (pays[p.method] || 0) + num(p.amount); });
      wh += d.totals.withholding;
    });
    const received = Object.values(pays).reduce((a, b) => a + b, 0) + wh;
    const byType = TYPE_ORDER.map(t => { const ds = list.filter(d => d.type === t); return { t, n: ds.length, sum: ds.reduce((s, d) => s + d.totals.total, 0) }; }).filter(x => x.n);
    const openInv = DB.docs.filter(d => d.type === 'tax' && balance(d) > 0.009).sort((a, b) => a.date.localeCompare(b.date));
    const age = d => Math.floor((Date.now() - new Date(d.due || d.date).getTime()) / 864e5);
    const yearRecv = DB.docs.filter(d => d.type === 'receipt' && d.status !== 'cancelled' && d.date.startsWith(String(new Date().getFullYear()))).reduce((s, d) => s + d.totals.total, 0);

    view.innerHTML = `<section class="band">
      <div class="row-head"><h1>דוחות</h1><div class="btns"><button class="btn ghost" id="repexp">ייצוא מסמכי התקופה (CSV)</button>
        ${SERVER ? `<a class="btn ghost" href="#openformat">קבצים במבנה אחיד</a>` : ''}</div></div>
      <div class="filters">
        <label>תקופה<select id="rp"><option value="">מותאם אישית</option>${Object.keys(P).map(k => `<option ${P[k][0] === rep.from && P[k][1] === rep.to ? 'selected' : ''}>${k}</option>`).join('')}</select></label>
        <label>מתאריך<input type="date" id="rf" value="${rep.from}"></label>
        <label>עד תאריך<input type="date" id="rt" value="${rep.to}"></label>
      </div>
      <div class="kpis">
        ${isPatur() ? `<div><span>תקבולים בתקופה</span><b>${money(received)}</b></div><div><span>תקבולים מתחילת השנה</span><b>${money(yearRecv)}</b></div>` : `
        <div><span>עסקאות חייבות (לפני מע"מ)</span><b>${money(taxable)}</b></div>
        <div><span>עסקאות פטורות / אפס</span><b>${money(exempt)}</b></div>
        <div><span>מע"מ עסקאות לדיווח</span><b>${money(vat)}</b></div>`}
        <div><span>סה"כ נגבה</span><b>${money(received)}</b></div>
      </div>
      <div class="cols">
        <div><h2>לפי סוג מסמך</h2>${byType.length ? `<table class="list"><thead><tr><th>סוג</th><th class="n">כמות</th><th class="n">סכום</th></tr></thead><tbody>${byType.map(x => `<tr><td>${TYPES[x.t].name}</td><td class="n">${x.n}</td><td class="n nw">${money(x.sum)}</td></tr>`).join('')}</tbody></table>` : empty('אין מסמכים בתקופה.')}</div>
        <div><h2>תקבולים לפי אמצעי תשלום</h2>${received ? `<div class="meters">${Object.keys(pays).map(k => `<div class="meter"><span>${PAY_METHODS[k]}</span><i><b style="width:${pays[k] / received * 100}%"></b></i><span class="nw">${money(pays[k])}</span></div>`).join('')}${wh ? `<div class="meter"><span>ניכוי במקור</span><i><b style="width:${wh / received * 100}%"></b></i><span class="nw">${money(wh)}</span></div>` : ''}</div>` : empty('אין תקבולים בתקופה.')}</div>
      </div>
      <h2>חשבוניות פתוחות לגבייה</h2>
      ${openInv.length ? `<div class="scroll"><table class="list stack"><thead><tr><th>חשבונית</th><th>לקוח</th><th>תאריך</th><th>לתשלום עד</th><th class="n">יתרה</th><th class="n">ימי פיגור</th></tr></thead>
      <tbody>${openInv.map(d => `<tr class="link" data-href="#doc/${d.id}"><td><a href="#doc/${d.id}">${d.number}</a></td><td>${esc(d.customer.name)}</td><td class="nw">${fmtDate(d.date)}</td><td class="nw">${fmtDate(d.due)}</td><td class="n nw">${money(balance(d))}</td><td class="n ${age(d) > 0 ? 'late' : ''}">${age(d) > 0 ? age(d) : ''}</td></tr>`).join('')}</tbody></table></div>` : empty('אין חשבוניות פתוחות.')}
      <p class="muted small">הדוח מסכם את המסמכים שהופקו במערכת ואינו מחליף דיווח של רואה חשבון. מסמכים מבוטלים אינם נכללים.</p>
    </section>`;
    $('#rp').onchange = e => { if (P[e.target.value]) { [rep.from, rep.to] = P[e.target.value]; reports(); } };
    $('#rf').onchange = e => { rep.from = e.target.value; reports(); };
    $('#rt').onchange = e => { rep.to = e.target.value; reports(); };
    $('#repexp').onclick = () => list.length ? download('report-' + rep.from + '-' + rep.to + '.csv', csv(docRows(list)), 'text/csv;charset=utf-8') : toast('אין מסמכים בתקופה', 'err');
  }

  /* ---------- מבנה אחיד (הוראה 36/1998, מפרט 1.31) ---------- */
  const ofDate = iso => iso ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + iso.slice(0, 4) : '';
  const ofNum = n => Number(n || 0).toLocaleString('he-IL');

  // דוח הפקה לפי נספח 4 (סעיף 5.4)
  function ofRunReport(r) {
    const recs = Object.keys(r.counts || {}).filter(k => r.counts[k] > 0);
    const NAMES = { A100: 'רשומת פתיחה', B100: 'תנועות בהנהלת חשבונות', B110: 'חשבון בהנהלת חשבונות', C100: 'כותרת מסמך', D110: 'פרטי מסמך', D120: 'פרטי קבלות', M100: 'פריטים במלאי', Z900: 'רשומת סיום' };
    const total = recs.reduce((a, k) => a + r.counts[k], 0);
    return `<div class="paper ofrep">
      <h2>הפקת קבצים במבנה אחיד</h2>
      <table class="kv">
        <tr><th>מספר עוסק מורשה</th><td dir="ltr">${esc(r.vat)}</td></tr>
        <tr><th>שם בית העסק</th><td>${esc(r.bizName)}</td></tr>
      </table>
      <p class="ofok">ביצוע ממשק פתוח הסתיים בהצלחה</p>
      <table class="kv">
        <tr><th>הנתונים נשמרו בנתיב</th><td dir="ltr" class="mono">${esc(r.path)}</td></tr>
        <tr><th>טווח תאריכים</th><td>מ-${ofDate(r.from)} עד ${ofDate(r.to)}</td></tr>
      </table>
      <h3>פירוט סך סוגי הרשומות בקובץ BKMVDATA.TXT</h3>
      <table class="list"><thead><tr><th>קוד רשומה</th><th>תיאור רשומה</th><th class="n">סך רשומות</th></tr></thead>
        <tbody>${recs.map(k => `<tr><td>${k}</td><td>${NAMES[k] || ''}</td><td class="n">${ofNum(r.counts[k])}</td></tr>`).join('')}
        <tr class="tot"><td></td><td>סה"כ</td><td class="n">${ofNum(total)}</td></tr></tbody></table>
      <table class="kv">
        <tr><th>הנתונים הופקו באמצעות תוכנת</th><td>${esc(r.software)}</td></tr>
        <tr><th>מספר תעודת רישום</th><td>${esc(r.regNumber || '—')}</td></tr>
        <tr><th>תאריך ושעת ההפקה</th><td>${esc(r.date)} ${esc(r.time)}</td></tr>
      </table>
    </div>`;
  }

  // דוח מסמכים לפי סעיף 2.6: כמות וסכום לכל סוג מסמך בנספח 1
  function ofDocsReport(rows, from, to) {
    const s = DB.settings;
    return `<div class="paper ofrep">
      <h2>דוח מסמכים לתקופה – לבדיקת הפקת מבנה אחיד</h2>
      <table class="kv">
        <tr><th>מספר עוסק</th><td dir="ltr">${esc(s.taxId)}</td></tr>
        <tr><th>שם בית העסק</th><td>${esc(s.bizName)}</td></tr>
        <tr><th>טווח תאריכים</th><td>מ-${ofDate(from)} עד ${ofDate(to)}</td></tr>
      </table>
      <table class="list"><thead><tr><th>קוד</th><th>סוג מסמך</th><th class="n">כמות</th><th class="n">סה"כ (ש"ח)</th></tr></thead>
        <tbody>${rows.map(x => `<tr class="${x.managed ? '' : 'mutedrow'}"><td>${x.code}</td><td>${esc(x.name)}${x.managed ? '' : ' <span class="muted small">(לא מנוהל בתוכנה)</span>'}</td><td class="n">${ofNum(x.count)}</td><td class="n nw">${money(x.sum)}</td></tr>`).join('')}</tbody></table>
      <p class="muted small">הסכומים כוללים מע"מ, למעט קבלות שבהן מוצג הסכום שהתקבל בפועל. מסמכים מבוטלים נכללים בקובץ ובדוח לפי המפרט.</p>
      <p class="muted small">הופק ב-${new Date().toLocaleString('he-IL')}</p>
    </div>`;
  }

  // שידור לרשות המסים (תוספת 1 להוראות המבנה האחיד)
  const UNI_STATUS = { Uploaded: 'הועלה, ממתין לעיבוד', Approved: 'נקלט ואושר', Rejected: 'נדחה', NotFound: 'לא נמצא ברשות' };
  function ofSendBlock(r, ita) {
    const sd = r.send || {};
    const when = iso => iso ? new Date(iso).toLocaleString('he-IL') : '';
    let body;
    if (sd.state === 'sent') {
      body = `<p><b>שודר לרשות המסים</b> ב-${when(sd.at)}${sd.sandbox ? ' <span class="badge">סביבת ניסוי</span>' : ''} · מזהה: <span dir="ltr" class="mono">${esc(sd.uniqueId)}</span></p>
        <table class="list"><thead><tr><th>קובץ</th><th>מזהה ברשות</th><th>סטטוס</th></tr></thead><tbody>
        ${sd.files.map(f => `<tr><td>${f.kind === 'INI' ? 'INI.TXT' : 'BKMVDATA.TXT'}</td><td dir="ltr" class="mono small">${esc(f.fileUniqueId)}</td><td>${esc(UNI_STATUS[f.status] || f.status)}${f.description ? `<div class="muted small">${esc(f.description)}</div>` : ''}</td></tr>`).join('')}
        </tbody></table>
        ${sd.checked ? `<p class="muted small">הסטטוס נבדק ב-${when(sd.checked)}</p>` : ''}
        <div class="btns no-print"><button class="btn ghost" id="ofstat">בדיקת סטטוס קליטה</button></div>`;
    } else if (!ita.enabled) {
      body = `<p class="muted">השידור לרשות המסים לא הוגדר בשרת (ita בקובץ config.php).</p>`;
    } else if (!ita.connected) {
      body = `<p>כדי לשדר את הקבצים יש להתחבר לרשות המסים.</p><div class="btns no-print"><a class="btn ghost" href="#settings">להגדרות ולחיבור</a></div>`;
    } else if (sd.state === 'none') {
      body = `<p><b>${esc(sd.error)}</b></p><p class="muted small">נבדק ב-${when(sd.at)}. אם תתקבל דרישה לתקופה הזו, אפשר לשדר מכאן.</p>
        <div class="btns no-print"><button class="btn ghost" id="ofsend">שידור לרשות המסים</button></div>`;
    } else {
      body = `${sd.state === 'error' ? `<p class="err-text">השידור נכשל ב-${when(sd.at)}: ${esc(sd.error)}</p>` : '<p>הקבצים עוד לא שודרו.</p>'}
        <div class="btns no-print"><button class="btn primary" id="ofsend">${sd.state === 'error' ? 'ניסיון שידור חוזר' : 'שידור לרשות המסים'}</button></div>`;
    }
    return `<div class="paper ofrep ofsend"><h3>שידור לרשות המסים</h3>${body}</div>`;
  }

  async function openFormat(runId) {
    if (!SERVER) { view.innerHTML = `<section class="band narrow"><h1>קבצים במבנה אחיד</h1>${empty('הפקת קבצים במבנה אחיד זמינה רק כשהמערכת רצה על שרת.')}</section>`; return; }
    if (!rep.from) [rep.from, rep.to] = periods()['השנה הקודמת'];
    view.innerHTML = `<section class="band"><p class="muted">טוען…</p></section>`;
    let runs = [], ita = {};
    try { const j = await api('bkmv_runs'); runs = j.runs || []; ita = j.ita || {}; } catch (e) { toast(e.message, 'err'); }
    const run = runId && runs.find(r => r.id === runId);
    if (run) {
      view.innerHTML = `<section class="band">
        <div class="row-head no-print"><h1>דוח הפקה</h1><div class="btns">
          <a class="btn primary" href="${API_URL}?a=bkmv_file&id=${encodeURIComponent(run.id)}">הורדת הקבצים (ZIP)</a>
          <button class="btn ghost" id="ofprint">הדפסה</button>
          <a class="btn ghost" href="#openformat">חזרה</a></div></div>
        ${ofRunReport(run)}
        ${ofSendBlock(run, ita)}
        <h2 class="no-print">מסמכים שנכללו בהפקה</h2>
        <div class="no-print">${ofDocsReport((run.docs || []).filter(x => x.count), run.from, run.to)}</div>
      </section>`;
      $('#ofprint').onclick = () => { try { window.print(); } catch (e) { toast('הדפסה אינה זמינה בדפדפן זה', 'err'); } };
      const act = (btn, action, okMsg) => btn && (btn.onclick = async () => {
        btn.disabled = true; btn.textContent = 'רגע…';
        try { await api(action, { id: run.id }); toast(okMsg, 'ok'); } catch (e) { toast(e.message, 'err'); }
        openFormat(run.id);
      });
      act($('#ofsend'), 'bkmv_send', 'הקבצים שודרו לרשות המסים');
      act($('#ofstat'), 'bkmv_send_status', 'הסטטוס עודכן');
      return;
    }
    const P = periods();
    view.innerHTML = `<section class="band">
      <div class="row-head no-print"><h1>קבצים במבנה אחיד</h1><div class="btns"><a class="btn ghost" href="#reports">חזרה לדוחות</a></div></div>
      <div class="no-print">
        <p class="muted">הפקת INI.TXT ו-BKMVDATA.TXT לפי הוראות ניהול פנקסים (מפרט 1.31). הקבצים נשמרים בשרת בנתיב OPENFRMT ומורדים כקובץ ZIP אחד.</p>
        <div class="filters">
          <label>תקופה<select id="ofp"><option value="">מותאם אישית</option>${Object.keys(P).map(k => `<option ${P[k][0] === rep.from && P[k][1] === rep.to ? 'selected' : ''}>${k}</option>`).join('')}</select></label>
          <label>מתאריך<input type="date" id="off" value="${rep.from}"></label>
          <label>עד תאריך<input type="date" id="oft" value="${rep.to}"></label>
        </div>
        <div class="btns ofbtns"><button class="btn primary" id="ofgo">הפקת קבצים</button><button class="btn ghost" id="ofsum">דוח מסמכים לתקופה</button></div>
      </div>
      <div id="ofout"></div>
      <h2 class="no-print">הפקות קודמות</h2>
      <div class="no-print scroll">${runs.length ? `<table class="list"><thead><tr><th>הופק</th><th>תקופה</th><th>נתיב</th><th class="n">רשומות</th><th>שידור</th></tr></thead>
        <tbody>${runs.map(r => `<tr class="link" data-href="#openformat/${esc(r.id)}"><td class="nw">${esc(r.date)} ${esc(r.time)}</td><td class="nw">${ofDate(r.from)} – ${ofDate(r.to)}</td><td dir="ltr" class="mono small">${esc(r.path)}</td><td class="n">${ofNum(Object.values(r.counts || {}).reduce((a, b) => a + b, 0))}</td><td>${!r.send ? '<span class="muted">לא שודר</span>' : r.send.state === 'error' ? '<span class="late">נכשל</span>' : r.send.state === 'none' ? '<span class="muted">אין דרישה</span>' : esc((r.send.files || []).every(f => f.status === 'Approved') ? 'אושר' : (r.send.files || []).some(f => f.status === 'Rejected') ? 'נדחה' : 'שודר')}</td></tr>`).join('')}</tbody></table>` : empty('עדיין לא הופקו קבצים.')}</div>
    </section>`;
    const rd = () => { rep.from = $('#off').value; rep.to = $('#oft').value; };
    $('#ofp').onchange = e => { if (P[e.target.value]) { [rep.from, rep.to] = P[e.target.value]; $('#off').value = rep.from; $('#oft').value = rep.to; } };
    $('#off').onchange = $('#oft').onchange = () => { rd(); $('#ofp').value = ''; };
    $('#ofgo').onclick = async e => {
      rd(); e.target.disabled = true;
      try {
        const r = await api('bkmv_create', { from: rep.from, to: rep.to });
        const st = r.send && r.send.state;
        toast(st === 'sent' ? 'הקבצים הופקו ושודרו לרשות המסים' : st === 'none' ? r.send.error : st === 'error' ? 'הקבצים הופקו, השידור נכשל' : 'הקבצים הופקו', st === 'error' ? 'err' : 'ok');
        location.hash = '#openformat/' + r.id;
      }
      catch (er) { toast(er.message, 'err'); e.target.disabled = false; }
    };
    $('#ofsum').onclick = async () => {
      rd();
      try {
        const j = await api('of_summary&from=' + encodeURIComponent(rep.from) + '&to=' + encodeURIComponent(rep.to));
        $('#ofout').innerHTML = `<div class="btns no-print"><button class="btn ghost" id="ofsp">הדפסת הדוח</button></div>${ofDocsReport(j.rows, rep.from, rep.to)}`;
        $('#ofsp').onclick = () => { document.body.classList.add('print-ofout'); try { window.print(); } finally { document.body.classList.remove('print-ofout'); } };
      } catch (er) { toast(er.message, 'err'); }
    };
  }

  /* ---------- הגדרות ---------- */
  function settings() {
    const s = DB.settings;
    const f = (k, label, type = 'text', extra = '') => `<label>${label}<input name="${k}" type="${type}" value="${esc(s[k])}" ${extra}></label>`;
    view.innerHTML = `<section class="band narrow">
      <h1>הגדרות העסק</h1>
      <form id="sf" novalidate>
        <fieldset><legend>פרטי העסק (יופיעו בכל מסמך)</legend>
          <div class="grid2">
            ${f('bizName', 'שם העסק *')}
            <label>סוג העסק<select name="bizType">${Object.keys(BIZ_TYPES).map(k => `<option value="${k}" ${s.bizType === k ? 'selected' : ''}>${BIZ_TYPES[k].name}</option>`).join('')}</select></label>
            ${f('taxId', 'מספר עוסק / ח.פ. *', 'text', 'inputmode="numeric"')}
            ${f('address', 'כתובת *')}
            ${f('phone', 'טלפון *', 'tel')}
            ${f('email', 'דוא"ל', 'email')}
            ${f('website', 'אתר')}
            <label>לוגו<input type="file" id="logo" accept="image/png,image/jpeg,image/webp,image/svg+xml"></label>
            <div class="logo-prev">${s.logo ? `<img src="${esc(s.logo)}" alt="לוגו"> <button type="button" class="btn ghost sm" id="rmlogo">הסרת הלוגו</button>` : '<span class="muted small">לא הועלה לוגו</span>'}</div>
          </div>
        </fieldset>
        <fieldset><legend>מסים וברירות מחדל</legend>
          <div class="grid2">
            ${f('vatRate', 'שיעור מע"מ (%)', 'number', 'step="any" min="0"')}
            ${f('allocThreshold', 'סף לדרישת מספר הקצאה (₪ לפני מע"מ)', 'number', 'min="0"')}
            ${f('payDays', 'ימי אשראי ברירת מחדל', 'number', 'min="0"')}
            <label class="full">פרטי חשבון בנק לתשלום<textarea name="bank" rows="2" placeholder="בנק, סניף, מספר חשבון, שם המוטב">${esc(s.bank)}</textarea></label>
            <label class="full">הערות ברירת מחדל למסמך<textarea name="defaultNotes" rows="2">${esc(s.defaultNotes)}</textarea></label>
            <label class="full">שורת תחתית במסמך<input name="footer" value="${esc(s.footer)}" placeholder="למשל: תודה שבחרתם בנו"></label>
          </div>
          <p class="muted small">שיעור המע"מ בישראל מינואר 2025: 18%. סף מספר ההקצאה משתנה לפי הוראות רשות המסים. כדאי לוודא את הערך העדכני.</p>
        </fieldset>
        <fieldset><legend>מספור מסמכים</legend>
          <p class="muted small">אפשר לקבוע מספר התחלתי לכל סוג מסמך רק לפני שהופק ממנו המסמך הראשון. אחר כך המספור רץ ורציף.</p>
          <div class="grid3">${TYPE_ORDER.map(t => `<label>${TYPES[t].name}<input type="number" min="1" name="cnt_${t}" value="${s.counters[t]}" ${typeUsed(t) ? 'readonly title="כבר הופקו מסמכים מסוג זה"' : ''}></label>`).join('')}</div>
        </fieldset>
        <div class="actions"><button class="btn primary lg">שמירת ההגדרות</button></div>
      </form>
      ${SERVER ? serverSection() : ''}
      <fieldset><legend>גיבוי ושחזור</legend>
        <p class="muted small">${SERVER ? 'הנתונים וקובצי המקור נשמרים בשרת. חובה לשמור מסמכים 7 שנים מתום שנת המס: הפעילו גיבוי אוטומטי של מסד הנתונים והקבצים ב-Hostinger, והורידו מדי פעם גם גיבוי מכאן.' : 'כל הנתונים נשמרים בדפדפן במחשב זה בלבד. חובה לשמור מסמכים 7 שנים מתום שנת המס: הורידו גיבוי באופן קבוע ושמרו אותו בשני מקומות לפחות (למשל מחשב וענן).'}</p>
        <p><b>הגיבוי האחרון:</b> ${s.lastBackup ? fmtDate(s.lastBackup) : 'טרם בוצע'}</p>
        <div class="btns"><button class="btn ghost" id="bk">הורדת גיבוי (JSON)</button>
        <label class="btn ghost file">שחזור מגיבוי<input type="file" id="rs" accept="application/json,.json" hidden></label>
        ${SERVER ? '' : '<button class="btn danger-ghost" id="wipe">מחיקת כל הנתונים</button>'}</div>
      </fieldset>
      <fieldset><legend>בקרה ותאימות</legend>
        <p class="muted small">כל מסמך שהופק נחתם בקוד אימות (גיבוב SHA-256) שמשורשר למסמך הקודם. הבדיקה מגלה שינוי של מסמך, מחיקה או מספור כפול. זו אינה חתימה אלקטרונית מאושרת לפי חוק חתימה אלקטרונית.</p>
        <div class="btns"><button class="btn ghost" id="verify">בדיקת שלמות המסמכים</button><button class="btn ghost" id="logexp">ייצוא יומן הפעולות (CSV)</button></div>
        <div id="verres"></div>
        <details class="audit"><summary>יומן פעולות (${DB.log.length})</summary>
          ${DB.log.length ? `<div class="scroll"><table class="list"><thead><tr><th>מועד</th><th>פעולה</th><th>פרטים</th></tr></thead><tbody>${DB.log.slice(-200).reverse().map(e => `<tr><td class="nw">${new Date(e.at).toLocaleString('he-IL')}</td><td>${esc(LOG_KINDS[e.kind] || LOG_KINDS_EXTRA[e.kind] || e.kind)}</td><td>${e.docId && getDoc(e.docId) ? `<a href="#doc/${e.docId}">${esc(e.info || docLabel(getDoc(e.docId)))}</a>` : esc(e.info)}</td></tr>`).join('')}</tbody></table></div>` : '<p class="muted">היומן ריק.</p>'}
        </details>
      </fieldset>
    </section>`;

    const form = $('#sf');
    // ציור מחדש (לוגו, גיבוי) בלי לאבד שדות שהוקלדו ועוד לא נשמרו
    const rerender = () => {
      const typed = Object.fromEntries(new FormData(form).entries());
      settings();
      Object.entries(typed).forEach(([k, v]) => { const el = $(`#sf [name="${k}"]`); if (el && !el.readOnly) el.value = v; });
    };
    form.onsubmit = e => {
      e.preventDefault();
      const data = Object.fromEntries(new FormData(form).entries());
      if (data.bizType === 'patur' && DB.settings.bizType !== 'patur' && DB.docs.some(d => TYPES[d.type].invoice)) {
        toast('שימו לב: עוסק פטור אינו רשאי להפיק חשבוניות מס', 'err');
      }
      Object.keys(data).forEach(k => {
        if (k.startsWith('cnt_')) {
          const t = k.slice(4);
          if (!typeUsed(t)) s.counters[t] = Math.max(1, parseInt(data[k], 10) || 1);
        } else s[k] = ['vatRate', 'allocThreshold', 'payDays'].includes(k) ? num(data[k]) : data[k].trim();
      });
      logEvent('settings');
      if (needSetup()) { save(); toast('שם העסק, מספר העוסק, כתובת וטלפון הם שדות חובה', 'err'); }
      else if (save()) toast('ההגדרות נשמרו', 'ok');
      else toast('השמירה נכשלה: ייתכן שהאחסון מלא', 'err');
    };
    $('#logo').onchange = e => {
      const file = e.target.files[0];
      if (!file) return;
      const img = new Image();
      const reader = new FileReader();
      reader.onload = () => {
        img.onload = () => {
          const scale = Math.min(1, 360 / Math.max(img.width, img.height));
          const cv = document.createElement('canvas');
          cv.width = Math.round(img.width * scale); cv.height = Math.round(img.height * scale);
          cv.getContext('2d').drawImage(img, 0, 0, cv.width, cv.height);
          s.logo = cv.toDataURL('image/png');
          save(); rerender(); toast('הלוגו עודכן', 'ok');
        };
        img.src = reader.result;
      };
      reader.readAsDataURL(file);
    };
    if ($('#rmlogo')) $('#rmlogo').onclick = () => { s.logo = ''; save(); rerender(); };
    $('#bk').onclick = () => {
      s.lastBackup = today(); logEvent('backup'); save();
      download('invoices-backup-' + today() + '.json', JSON.stringify(DB, null, 1), 'application/json');
      rerender();
    };
    $('#rs').onchange = e => {
      const file = e.target.files[0];
      if (!file) return;
      const r = new FileReader();
      r.onload = () => {
        try {
          const data = JSON.parse(r.result);
          if (!data || !data.settings || !Array.isArray(data.docs)) throw new Error('bad');
          confirmBox('שחזור מגיבוי', `הגיבוי מכיל ${data.docs.length} מסמכים ו-${(data.customers || []).length} לקוחות. הנתונים הקיימים יוחלפו.`, 'שחזור', () => {
            if (SERVER) {
              api('import', data).then(loadServerState).then(() => { toast('הנתונים יובאו לשרת', 'ok'); settings(); }).catch(er => toast(er.message, 'err'));
              return;
            }
            localStorage.setItem(DB_KEY, JSON.stringify(data));
            DB = load(); logEvent('restore'); save(); toast('הנתונים שוחזרו', 'ok'); settings();
          }, true);
        } catch (err) { toast('הקובץ אינו גיבוי תקין', 'err'); }
      };
      r.readAsText(file);
    };
    $('#verify').onclick = async () => {
      $('#verres').innerHTML = '<p class="muted">בודק…</p>';
      let probs;
      if (SERVER) {
        try { probs = (await api('verify')).problems; } catch (e) { probs = [e.message]; }
      } else probs = await verifyChain();
      $('#verres').innerHTML = probs.length
        ? `<ul class="checks">${probs.map(x => `<li class="err">${esc(x)}</li>`).join('')}</ul>`
        : `<ul class="checks"><li class="okline">כל ${DB.docs.length} המסמכים תקינים: לא שונו, לא נמחקו ואין מספרים כפולים.</li></ul>`;
    };
    $('#logexp').onclick = () => download('audit-log-' + today() + '.csv', csv([['מועד', 'פעולה', 'מסמך', 'פרטים']].concat(DB.log.map(e => [new Date(e.at).toLocaleString('he-IL'), LOG_KINDS[e.kind] || LOG_KINDS_EXTRA[e.kind] || e.kind, e.docId && getDoc(e.docId) ? docLabel(getDoc(e.docId)) : '', e.info]))), 'text/csv;charset=utf-8');
    bindServerSection();
    if ($('#wipe')) $('#wipe').onclick = () => (DB.docs.length && s.lastBackup !== today()) ? toast('לפני מחיקה יש להוריד גיבוי היום', 'err') : modal(`<h2>מחיקת כל הנתונים</h2><p>כל המסמכים, הלקוחות וההגדרות יימחקו מהדפדפן. חובה לשמור מסמכים חשבונאיים 7 שנים, לכן הורידו גיבוי לפני כן.</p>
      <label>להמשך הקלידו: מחיקה<input id="wc"></label>
      <div class="actions"><button class="btn danger" id="wok">מחיקה</button><button class="btn ghost" data-close>ביטול</button></div>`, body => {
      $('#wok', body).onclick = () => {
        if ($('#wc', body).value.trim() !== 'מחיקה') return toast('יש להקליד "מחיקה"', 'err');
        DB = defaultDB(); save(); closeModal(); toast('כל הנתונים נמחקו'); location.hash = '#dashboard';
      };
    });
  }

  /* ---------- ניהול מערכת: עסקים ומשתמשים (מנהל בלבד) ---------- */
  const BIZ_TYPES_ADMIN = { morshe: 'עוסק מורשה', company: 'חברה בע"מ', patur: 'עוסק פטור' };
  const when = v => v ? new Date(v.replace(' ', 'T') + 'Z').toLocaleString('he-IL', { dateStyle: 'short', timeStyle: 'short' }) : '—';

  async function adminView(bizId) {
    if (!SERVER || SERVER.role !== 'admin') { location.hash = '#dashboard'; return; }
    const hash = location.hash;
    view.innerHTML = `<section class="band"><div id="al"><p class="muted">טוען…</p></div></section>`;
    let data;
    try { data = await api('admin_list'); } catch (e) { $('#al').innerHTML = empty(esc(e.message)); return; }
    if (location.hash !== hash) return;
    const status = b => b.active ? '<span class="badge st-issued">פעיל</span>' : '<span class="badge st-cancelled">מושבת</span>';

    /* רשימת העסקים: שורה לכל עסק */
    if (!bizId) {
      $('#al').innerHTML = `<div class="row-head"><h1>ניהול מערכת</h1><div class="btns"><button class="btn ghost" id="demobiz">עסק בדיקה לסימולטור</button><button class="btn primary" id="addbiz">עסק חדש</button></div></div>
        <p class="muted">כל עסק עובד בנפרד: לקוחות, מסמכים, מספור, תעודת חתימה וחיבור לרשות המסים משלו. לחיצה על עסק פותחת את הפרטים והמשתמשים שלו.</p>
        <div class="scroll"><table class="list stack"><thead><tr><th>עסק</th><th>מספר עוסק / ח.פ.</th><th>סוג</th><th class="n">משתמשים</th><th class="n">מסמכים</th><th>מסמך אחרון</th><th>סטטוס</th></tr></thead>
        <tbody>${data.businesses.map(b => `<tr class="link" data-href="#admin/${b.id}"><td><a href="#admin/${b.id}"><b>${esc(b.name)}</b></a>${b.id === 1 ? ' <span class="badge">ראשי</span>' : ''}</td>
          <td>${esc(b.settings.taxId) || '—'}</td><td>${BIZ_TYPES_ADMIN[b.settings.bizType] || ''}</td><td class="n">${b.users.length}</td><td class="n">${b.docs}</td>
          <td class="nw">${b.lastDoc ? fmtDate(b.lastDoc) : '—'}</td><td>${status(b)}</td></tr>`).join('')}</tbody></table></div>`;
      $('#addbiz').onclick = () => bizDialog();
      $('#demobiz').onclick = () => demoDialog();
      return;
    }

    /* דף עסק: כל הפרטים והמשתמשים */
    const b = data.businesses.find(x => x.id === +bizId);
    if (!b) { $('#al').innerHTML = empty('העסק לא נמצא.', '<a class="btn ghost" href="#admin">לכל העסקים</a>'); return; }
    const me = data.me, v = b.settings;
    $('#al').innerHTML = `<a href="#admin" class="back">→ לכל העסקים</a>
      <div class="row-head"><h1>${esc(b.name)}</h1>
        <div class="btns"><button class="btn ghost" id="editbiz">עריכת פרטים</button><button class="btn primary" id="adduser">הוספת משתמש</button>
        ${b.id === 1 ? '' : `<button class="btn ${b.active ? 'danger-ghost' : 'ghost'}" id="bizactive">${b.active ? 'השבתת העסק' : 'הפעלת העסק'}</button>`}</div></div>
      <p>${status(b)} ${b.id === 1 ? '<span class="badge">העסק הראשי</span>' : ''}</p>
      <article class="admbiz"><h2>פרטי העסק</h2>
      <dl class="facts"><dt>שם</dt><dd>${esc(v.bizName) || '—'}</dd><dt>סוג</dt><dd>${BIZ_TYPES_ADMIN[v.bizType] || '—'}</dd>
        <dt>מספר עוסק / ח.פ.</dt><dd>${esc(v.taxId) || '—'}</dd><dt>כתובת</dt><dd>${esc(v.address) || '—'}</dd>
        <dt>טלפון</dt><dd>${esc(v.phone) || '—'}</dd><dt>דוא"ל</dt><dd>${esc(v.email) || '—'}</dd>
        <dt>מסמכים</dt><dd>${b.docs}${b.lastDoc ? ' · אחרון ' + fmtDate(b.lastDoc) : ''}</dd><dt>נפתח</dt><dd>${when(b.created)}</dd></dl></article>
      <article class="admbiz"><h2>משתמשים</h2>
      <div class="scroll"><table class="list stack"><thead><tr><th>משתמש</th><th>תפקיד</th><th>סטטוס</th><th>כניסה אחרונה</th><th></th></tr></thead><tbody>
      ${b.users.map(u => `<tr><td><b>${esc(u.username)}</b>${u.id === me ? ' <span class="muted small">(אתה)</span>' : ''}</td>
        <td>${u.role === 'admin' ? 'מנהל מערכת' : 'משתמש'}</td><td>${status(u)}</td><td class="nw">${when(u.lastLogin)}</td>
        <td><div class="btns"><button class="btn ghost sm" data-pw="${u.id}" data-name="${esc(u.username)}">איפוס סיסמה</button>
        ${u.id === me ? '' : `<button class="btn ghost sm" data-uactive="${u.id}" data-on="${u.active ? 0 : 1}">${u.active ? 'השבתה' : 'הפעלה'}</button>
          ${b.id === 1 ? `<button class="btn ghost sm" data-role="${u.id}" data-to="${u.role === 'admin' ? 'user' : 'admin'}">${u.role === 'admin' ? 'הסרת ניהול' : 'הפיכה למנהל'}</button>` : ''}
          <button class="btn danger-ghost sm" data-udel="${u.id}" data-name="${esc(u.username)}">מחיקה</button>`}</div></td></tr>`).join('')
        || '<tr><td colspan="5" class="muted">אין משתמשים</td></tr>'}
      </tbody></table></div></article>`;

    const again = () => adminView(bizId);
    const act = (fn, msg) => fn.then(() => { toast(msg, 'ok'); again(); }).catch(e => toast(e.message, 'err'));
    $('#editbiz').onclick = () => bizDialog(b);
    $('#adduser').onclick = () => userDialog(b);
    if ($('#bizactive')) $('#bizactive').onclick = () => {
      const go = () => act(api('admin_business_update', { id: b.id, active: !b.active }), b.active ? 'העסק הושבת' : 'העסק הופעל');
      b.active ? confirmBox('השבתת העסק', 'כל המשתמשים של העסק ינותקו ולא יוכלו להיכנס. המסמכים נשמרים, ואפשר להפעיל את העסק מחדש בכל עת.', 'השבתה', go, true) : go();
    };
    $$('[data-uactive]').forEach(x => x.onclick = () => act(api('admin_user_update', { id: +x.dataset.uactive, active: x.dataset.on === '1' }), x.dataset.on === '1' ? 'המשתמש הופעל' : 'המשתמש הושבת ונותק'));
    $$('[data-role]').forEach(x => x.onclick = () => act(api('admin_user_update', { id: +x.dataset.role, role: x.dataset.to }), 'התפקיד עודכן'));
    $$('[data-udel]').forEach(x => x.onclick = () => confirmBox('מחיקת משתמש', `המשתמש <b>${esc(x.dataset.name)}</b> יימחק. המסמכים של העסק לא נפגעים.`, 'מחיקה',
      () => act(api('admin_user_update', { id: +x.dataset.udel, delete: true }), 'המשתמש נמחק'), true));
    $$('[data-pw]').forEach(x => x.onclick = () => modal(`<h2>איפוס סיסמה: ${esc(x.dataset.name)}</h2>
      <form id="rpf" novalidate><label>סיסמה חדשה (10 תווים לפחות)<input name="password" type="text" autocomplete="off" value="${genPass()}"></label>
      <p class="muted small">העבירו את הסיסמה למשתמש בדרך בטוחה. אם הוא מחובר כרגע, הוא ינותק.</p>
      <div class="actions"><button class="btn primary">איפוס</button><button type="button" class="btn ghost" data-close>ביטול</button></div></form>`, body => {
      $('#rpf', body).onsubmit = e => { e.preventDefault(); act(api('admin_user_update', { id: +x.dataset.pw, password: e.target.password.value }).then(closeModal), 'הסיסמה אופסה'); };
    }));
  }

  function genPass() {
    const abc = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    return Array.from(crypto.getRandomValues(new Uint32Array(14)), n => abc[n % abc.length]).join('');
  }

  function bizDialog(b) {
    const edit = b && b.id;
    const v = edit ? b.settings : { bizName: '', bizType: 'morshe', taxId: '', address: '', phone: '', email: '' };
    modal(`<h2>${edit ? 'עריכת פרטי העסק' : 'עסק חדש'}</h2>
      <form id="bf" class="grid2" novalidate>
        <label>שם העסק *<input name="bizName" value="${esc(v.bizName)}" required></label>
        <label>סוג העסק<select name="bizType">${Object.entries(BIZ_TYPES_ADMIN).map(([k, n]) => `<option value="${k}" ${v.bizType === k ? 'selected' : ''}>${n}</option>`).join('')}</select></label>
        <label>מספר עוסק / ח.פ.<input name="taxId" value="${esc(v.taxId)}" inputmode="numeric"></label>
        ${edit ? `<label>טלפון<input name="phone" value="${esc(v.phone)}"></label><label>כתובת<input name="address" value="${esc(v.address)}"></label>
          <label>דוא"ל<input name="email" type="email" value="${esc(v.email)}"></label>`
        : `<label>שם משתמש לבעל העסק *<input name="username" autocomplete="off" required></label>
          <label>סיסמה ראשונית *<input name="password" type="text" autocomplete="off" value="${genPass()}"></label>
          <p class="muted small full">שאר הפרטים (כתובת, טלפון, לוגו) בעל העסק ממלא בהגדרות אחרי הכניסה הראשונה.</p>`}
        <div class="actions full"><button class="btn primary">${edit ? 'שמירה' : 'פתיחת העסק'}</button><button type="button" class="btn ghost" data-close>ביטול</button></div>
      </form>`, body => {
      $('#bf', body).onsubmit = async e => {
        e.preventDefault();
        const f = Object.fromEntries(new FormData(e.target).entries());
        if (!f.bizName.trim()) return toast('יש להזין את שם העסק', 'err');
        try {
          if (edit) {
            const { username, password, ...settings } = f;
            await api('admin_business_update', { id: b.id, settings });
            if (b.id === 1 && DB.settings) Object.assign(DB.settings, settings);
          } else {
            const r = await api('admin_business_create', { name: f.bizName, bizType: f.bizType, taxId: f.taxId, username: f.username, password: f.password });
            closeModal(); toast('העסק נפתח. מסרו לבעל העסק את שם המשתמש והסיסמה.', 'ok'); location.hash = '#admin/' + r.id; return;
          }
          closeModal(); toast('הפרטים נשמרו', 'ok'); adminView(b.id);
        } catch (er) { toast(er.message, 'err'); }
      };
    });
  }

  // עסק בדיקה עם מאות מסמכים, להרצת הקובץ במבנה אחיד בסימולטור של רשות המסים (2,000 רשומות לפחות)
  function demoDialog() {
    modal(`<h2>עסק בדיקה לסימולטור</h2>
      <p class="muted small">ייפתח עסק נפרד בשם "עסק בדיקה לסימולטור" עם לקוחות ומסמכים מכל הסוגים על פני השנה הקודמת: חשבוניות, חשבוניות מס/קבלה, קבלות בכל אמצעי התשלום, זיכויים, תעודות משלוח ומסמכים מבוטלים. העסקים האחרים לא מושפעים.</p>
      <form id="df" class="grid2" novalidate>
        <label>מספר עוסק לעסק הבדיקה<input name="taxId" inputmode="numeric" value="${esc(DB.settings.taxId)}"></label>
        <label>מספר מסמכים<input name="docs" type="number" min="100" max="3000" value="800"></label>
        <div class="full" id="dprog"></div>
        <div class="actions full"><button class="btn primary" id="dgo">יצירה</button><button type="button" class="btn ghost" data-close>סגירה</button></div>
      </form>`, body => {
      $('#df', body).onsubmit = async e => {
        e.preventDefault();
        const f = Object.fromEntries(new FormData(e.target).entries());
        const go = $('#dgo', body), prog = $('#dprog', body);
        go.disabled = true;
        try {
          const r = await api('admin_demo_create', { taxId: f.taxId, docs: Number(f.docs) });
          let st = { done: 0, target: r.target };
          while (st.done < st.target) {
            prog.innerHTML = `<p>מפיק מסמכים… ${st.done} מתוך ${st.target}</p><div class="meter"><i><b style="width:${st.done / st.target * 100}%"></b></i></div>`;
            st = await api('admin_demo_fill', { id: r.id });
          }
          prog.innerHTML = `<p><b>העסק מוכן: ${st.target} מסמכים לשנת ${r.year}.</b></p>
            <p>שם משתמש: <b dir="ltr">${esc(r.username)}</b> · סיסמה: <b dir="ltr">${esc(r.password)}</b></p>
            <p class="muted small">שמרו את הפרטים. אחרי יציאה וכניסה עם המשתמש הזה: דוחות ← קבצים במבנה אחיד ← "השנה הקודמת" ← הפקת קבצים. את INI.TXT ו-BKMVDATA.TXT מהקובץ שמורד מעלים לסימולטור.</p>`;
          go.remove();
        } catch (er) { toast(er.message, 'err'); go.disabled = false; }
      };
    });
  }

  function userDialog(b) {
    modal(`<h2>משתמש חדש: ${esc(b.name)}</h2>
      <form id="uf" novalidate>
        <label>שם משתמש<input name="username" autocomplete="off" required></label>
        <label>סיסמה ראשונית (10 תווים לפחות)<input name="password" type="text" autocomplete="off" value="${genPass()}"></label>
        ${b.id === 1 ? '<label class="check"><input type="checkbox" name="admin"> מנהל מערכת (גישה לדף הניהול)</label>' : ''}
        <p class="muted small">המשתמש יראה ויפיק מסמכים של העסק הזה בלבד.</p>
        <div class="actions"><button class="btn primary">הוספה</button><button type="button" class="btn ghost" data-close>ביטול</button></div>
      </form>`, body => {
      $('#uf', body).onsubmit = async e => {
        e.preventDefault();
        const f = e.target;
        try {
          await api('admin_user_create', { businessId: b.id, username: f.username.value, password: f.password.value, role: f.admin && f.admin.checked ? 'admin' : 'user' });
          closeModal(); toast('המשתמש נוסף', 'ok'); adminView(b.id);
        } catch (er) { toast(er.message, 'err'); }
      };
    });
  }

  /* ---------- שרת: חשבון, רשות המסים, חתימה ---------- */
  function serverSection() {
    const ita = SERVER.ita || {};
    return `<fieldset><legend>שרת וחיבורים</legend>
      <p>מחובר כ-<b>${esc(SERVER.user)}</b>${SERVER.business ? ' · עסק: <b>' + esc(SERVER.business) + '</b>' : ''} · <button type="button" class="btn ghost sm" id="logout">יציאה</button></p>
      <h3>רשות המסים: מספרי הקצאה</h3>
      <p>${!ita.enabled ? 'החיבור לא הוגדר בקובץ config.php. עד אז מזינים מספרי הקצאה ידנית.'
        : ita.connected ? `<span class="ok">✓ מחובר (${esc(ita.environment)})</span>. מספר הקצאה יתבקש אוטומטית בעת ההפקה.`
        : 'החיבור מוגדר אך עדיין לא אושר באזור האישי ברשות המסים.'}</p>
      <div class="btns">${ita.enabled && !ita.connected ? `<a class="btn primary" href="${API_URL}?a=ita_connect">חיבור לרשות המסים</a>` : ''}
      ${ita.connected ? '<button type="button" class="btn ghost" id="itaoff">ניתוק</button>' : ''}</div>
      <h3>חתימה אלקטרונית על PDF</h3>
      ${sigHTML(SERVER.signature || {})}
      <h3>שינוי סיסמה</h3>
      <form id="pwf" class="grid2" novalidate>
        <label>סיסמה נוכחית<input type="password" name="current" autocomplete="current-password"></label>
        <label>סיסמה חדשה (10 תווים לפחות)<input type="password" name="next" autocomplete="new-password"></label>
        <div class="full"><button class="btn ghost">עדכון סיסמה</button></div>
      </form>
    </fieldset>`;
  }

  function sigHTML(g) {
    if (g.source === 'config') return '<p><span class="ok">✓ פעילה</span>: כל קובץ PDF נחתם בתעודה מגורם מאשר שהוגדרה בקובץ config.php.</p>';
    if (g.source === 'self') return `<p><span class="ok">✓ פעילה</span>: חתימה אלקטרונית מאובטחת בתעודה שנוצרה בשרת של העסק. כל קובץ PDF נחתם בה.</p>
      <dl class="facts"><dt>על שם</dt><dd>${esc(g.name)} · ${esc(g.taxId)}</dd><dt>נוצרה</dt><dd>${new Date(g.created).toLocaleDateString('he-IL')}</dd>
      <dt>בתוקף עד</dt><dd>${fmtDate(g.notAfter)}</dd><dt>טביעת אצבע (SHA-256)</dt><dd><code class="fp" dir="ltr">${esc(g.fingerprint)}</code></dd></dl>
      <p class="muted small">שמרו את טביעת האצבע ומסרו אותה ללקוחות ולרואה החשבון: היא מאפשרת לוודא שחתימה על מסמך שייכת לעסק. החתימה תופיע ב-PDF כ"חותם לא מוכר", כי התעודה לא הונפקה על ידי גורם מאשר.</p>
      <div class="btns"><button type="button" class="btn ghost" id="fpcopy">העתקת טביעת האצבע</button><a class="btn ghost" href="${API_URL}?a=cert_download">הורדת התעודה הציבורית</a><button type="button" class="btn ghost" id="certnew">החלפת התעודה</button></div>`;
    return `<p>אין תעודת חתימה. קובצי ה-PDF נשמרים בארכיון עם קוד אימות, ללא חתימה אלקטרונית.</p>
      <p class="muted small">אפשר ליצור כאן תעודה עצמית לחתימה אלקטרונית מאובטחת. המפתח הפרטי נוצר בשרת שלכם ולא יוצא ממנו. מומלץ לוודא עם רואה החשבון שתעודה עצמית מספיקה לכם.</p>
      <div class="btns"><button type="button" class="btn primary" id="certnew">יצירת תעודת חתימה</button></div>`;
  }

  function certDialog(replace) {
    modal(`<h2>${replace ? 'החלפת תעודת החתימה' : 'יצירת תעודת חתימה'}</h2>
      <p>התעודה תיווצר על שם <b>${esc(DB.settings.bizName)}</b>, מספר עוסק <b>${esc(DB.settings.taxId)}</b>, בתוקף ל-10 שנים. מסמכים שיופקו מעכשיו ייחתמו בה.${replace ? ' התעודה הקודמת תישמר בארכיון, כדי שאפשר יהיה לאמת מסמכים ישנים.' : ''}</p>
      <form id="cf2" novalidate><label>לאישור, הקלידו את סיסמת הכניסה שלכם<input type="password" name="password" autocomplete="current-password"></label>
      <div class="actions"><button class="btn primary">${replace ? 'החלפה' : 'יצירה'}</button><button type="button" class="btn ghost" data-close>ביטול</button></div></form>`, body => {
      $('#cf2', body).onsubmit = async e => {
        e.preventDefault();
        try {
          toast('יוצר תעודה…');
          SERVER.signature = await api('cert_create', { password: e.target.password.value, replace });
          closeModal(); toast('תעודת החתימה נוצרה', 'ok'); settings();
        } catch (er) { toast(er.message, 'err'); }
      };
    });
  }

  function bindServerSection() {
    if (!SERVER) return;
    const g = SERVER.signature || {};
    if ($('#certnew')) $('#certnew').onclick = () => certDialog(g.source === 'self');
    if ($('#fpcopy')) $('#fpcopy').onclick = () => navigator.clipboard.writeText(g.fingerprint).then(() => toast('הועתק', 'ok'), () => toast('ההעתקה נחסמה', 'err'));
    $('#logout').onclick = () => api('logout', {}).finally(() => location.reload());
    if ($('#itaoff')) $('#itaoff').onclick = () => api('ita_disconnect', {}).then(loadServerState).then(settings).catch(e => toast(e.message, 'err'));
    $('#pwf').onsubmit = e => {
      e.preventDefault();
      api('password', Object.fromEntries(new FormData(e.target).entries()))
        .then(() => { e.target.reset(); toast('הסיסמה עודכנה', 'ok'); }).catch(er => toast(er.message, 'err'));
    };
  }

  function authScreen(kind) {
    $$('.nav').forEach(n => { n.hidden = true; });
    view.innerHTML = `<section class="band narrow auth">
      <div class="brandbig" dir="ltr"><img src="img/logo.svg" alt=""><span><b>Pro</b>Invoice</span></div>
      <h1>${kind === 'setup' ? 'הגדרה ראשונית' : 'כניסה'}</h1>
      <p class="muted">${kind === 'setup' ? 'יוצרים משתמש לבעל העסק. רק מי שיודע את הסיסמה יוכל להפיק ולצפות במסמכים.' : 'המערכת מחוברת לשרת. יש להיכנס כדי להמשיך.'}</p>
      <form id="af" novalidate>
        <label>שם משתמש<input name="username" autocomplete="username" required></label>
        <label>סיסמה${kind === 'setup' ? ' (10 תווים לפחות)' : ''}<input name="password" type="password" autocomplete="${kind === 'setup' ? 'new-password' : 'current-password'}" required></label>
        <div class="actions"><button class="btn primary lg">${kind === 'setup' ? 'יצירת משתמש' : 'כניסה'}</button></div>
      </form></section>`;
    $('#af').onsubmit = async e => {
      e.preventDefault();
      try {
        await api(kind, Object.fromEntries(new FormData(e.target).entries()));
        await loadServerState();
        $$('.nav').forEach(n => { n.hidden = false; });
        route();
      } catch (er) { toast(er.message, 'err'); }
    };
  }

  /* נתונים שנשמרו בדפדפן לפני המעבר לשרת */
  function localLeftovers() {
    try {
      const raw = localStorage.getItem(DB_KEY);
      const d = raw && JSON.parse(raw);
      return d && Array.isArray(d.docs) && d.docs.length ? d : null;
    } catch (e) { return null; }
  }

  window.addEventListener('pay-error', e => toast(e.detail, 'err'));

  /* ---------- התחלה ---------- */
  if (!(() => { try { localStorage.setItem('pay.t', '1'); localStorage.removeItem('pay.t'); return true; } catch (e) { return false; } })()) {
    $('#storage-warn').hidden = false;
  }
  async function boot() {
    let sess = null;
    if (location.protocol.startsWith('http')) {
      try { sess = await api('session'); } catch (e) { sess = null; }
    }
    if (sess && sess.server) {
      document.body.classList.add('server');
      $('#storage-warn').hidden = true;
      if (sess.needsSetup) return authScreen('setup');
      if (!sess.loggedIn) return authScreen('login');
      await loadServerState();
      return route();
    }
    await sealLocal();
    route();
  }

  /* מסמכים שהופקו לפני הוספת קוד האימות נחתמים פעם אחת, לפי סדר ההפקה */
  async function sealLocal() {
    if (window.crypto && crypto.subtle && DB.docs.some(d => !d.hash)) {
      let prev = '0';
      for (const d of DB.docs) {
        if (!d.hash) { d.prevHash = prev; d.hash = await sha256(prev + '|' + docPayload(d)); }
        prev = d.hash;
      }
      logEvent('seal', '', 'חתימת מסמכים קיימים');
      save();
    }
  }
  boot().catch(e => { console.error(e); toast(e.message, 'err'); route(); });
}
