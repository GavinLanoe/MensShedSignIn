// Lobby screen preview: answers the sign-in screen's requests in the browser, like public/api.php does, using the pretend
// people in window.PREVIEW (put in by build.js). Nothing is stored or sent. Loaded before kiosk.js.
(function () {
  'use strict';
  const D = window.PREVIEW;
  const people = D.people.map((p, i) => Object.assign({ id: i + 1 }, p));
  const MODES = {
    sat: { kind: 'scheduled', name: 'Saturday breakfast session', start: '10:00', end: '14:00', food: D.food },
    wed: { kind: 'scheduled', name: 'Wednesday workshop', start: '09:00', end: '14:00', food: [] },
    extra: { kind: 'extra', name: 'Open workshop', start: '18:00', food: [] },
    outside: { kind: 'outside', name: 'Outside session times', food: [] },
    closed: null,
  };
  let mode = 'sat';
  let pending = null, newVisitor = false;
  const signins = []; // { person, mode, time, food, out }

  const norm = (s) => String(s || '').trim().toLowerCase().replace(/\s+/g, ' ');
  const pcClean = (s) => {
    const p = String(s || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
    return p.length > 3 ? p.slice(0, -3) + ' ' + p.slice(-3) : p;
  };
  const tail = (s) => String(s || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(-3);
  const tidy = (s) => {
    s = String(s || '').trim().replace(/\s+/g, ' ');
    if (s === s.toLowerCase() || s === s.toUpperCase()) {
      s = s.toLowerCase().replace(/(^|[\s(-])(\S)/g, (m, a, b) => a + b.toUpperCase()).replace(/\(([^)]*)\)/g, (m, x) => '(' + x.toLowerCase() + ')');
    }
    return s;
  };
  const validEmail = (e) => /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(e);
  const mask = (e) => e[0] + '••••••@' + e.split('@')[1];
  const now = () => new Date().toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
  const open = () => signins.filter((s) => !s.out);
  const fail = (error, message, extra) => Object.assign({ ok: false, error, message }, extra || {});

  function member() {
    if (!pending) return null;
    const base = pending.isNew ? Object.assign({ type: 'visitor' }, pending.isNew) : pending.person;
    return Object.assign({}, base, pending.changes);
  }
  function payload() {
    const m = member(), s = MODES[mode];
    const visitor = pending.kind === 'visitor';
    const canEmail = validEmail(m.email || '');
    return {
      ok: true, already: false, kind: pending.kind, is_new: !!pending.isNew, first_name: m.first,
      details: { name: m.first + ' ' + m.last, first_name: m.first, last_name: m.last, email: m.email || '', address: m.address || '', postcode: m.postcode },
      contact: { name: m.ename || '', phone: m.ephone || '' },
      food: s.food.map((n, i) => ({ id: i + 1, name: n })),
      hs_title: visitor ? D.hs_visitor_title : D.hs_title, hs_text: visitor ? D.hs_visitor_text : D.hs_text,
      can_email: canEmail, email_masked: canEmail ? mask(m.email) : '',
    };
  }
  function contactFields(b) {
    const name = tidy(b.emergency_name), phone = String(b.emergency_phone || '').trim();
    if (!name || !phone) return fail('input', 'Please give the name and phone number of someone we can contact in an emergency.');
    if (!/^\+?[0-9 ()-]{6,25}$/.test(phone)) return fail('input', "That phone number doesn't look right. Please check it.");
    return { ename: name, ephone: phone };
  }
  function visitorFields(b) {
    const f = { first: tidy(b.first_name), last: tidy(b.last_name), email: String(b.email || '').trim(), address: tidy(b.address), postcode: pcClean(b.postcode) };
    const missing = [];
    if (!f.first) missing.push('first name');
    if (!f.last) missing.push('surname');
    if (!f.address) missing.push('address');
    if (f.postcode.replace(' ', '').length < 5) missing.push('full postcode');
    if (missing.length) return fail('input', 'Please fill in your ' + missing.join(', ') + '.');
    if (f.email && !validEmail(f.email)) return fail('input', "That email address doesn't look right. Please check it, or leave it empty if you don't have one.");
    const c = contactFields(b);
    return c.ok === false ? c : Object.assign(f, c);
  }

  // Committee bar: someone from "People to try" shows once signed in here; the others are pretend already in.
  function committee() {
    return (D.committee || []).filter((c) => {
      const p = people.find((x) => x.first === c.first && x.last === c.last);
      return p ? open().some((x) => x.person === p) : !!c.is_in;
    }).map((c) => ({ first_name: c.first, photo: c.photo }));
  }

  const handlers = {
    status() {
      const s = MODES[mode];
      return {
        ok: true, site_name: "Men's Shed Guernsey", demo: false, open: !!s, kind: s ? s.kind : '',
        label: !s ? '' : s.kind === 'scheduled' ? s.name + ', ' + s.start + ' to ' + s.end : s.kind === 'extra' ? s.name + ' (started at ' + s.start + ')' : '',
        next: { name: 'Wednesday workshop', when: 'Wednesday 09:00–14:00', date: D.next_wed },
        reset_seconds: 15, now: now(), committee: committee(),
      };
    },
    lookup(b) {
      const s = MODES[mode];
      if (!s) return fail('closed', 'Sign-in is closed at the moment.');
      pending = null; newVisitor = false;
      const first = norm(b.first_name);
      let found;
      if (b.kind === 'visitor') {
        const pc = pcClean(b.postcode);
        if (!first || pc.replace(' ', '').length < 5) return fail('input', 'Please enter your first name and your full postcode.');
        found = people.filter((p) => norm(p.first) === first && p.postcode.replace(' ', '') === pc.replace(' ', ''));
        if (!found.length) { newVisitor = true; return fail('new_visitor', '', { first_name: tidy(b.first_name), postcode: pc }); }
      } else {
        const t = tail(b.postcode);
        if (!first || t.length !== 3) return fail('input', 'Please enter your first name and the last 3 characters of your postcode.');
        found = people.filter((p) => norm(p.first) === first && tail(p.postcode) === t);
        if (!found.length) return fail('not_found', "Sorry, we couldn't find you. Please check your first name and postcode. If you are not a member, go back and choose Visitor.");
      }
      if (found.length > 1) return fail('ambiguous', 'More than one person matches those details. Please ask a volunteer to sign you in.');
      const p = found[0];
      const already = open().find((x) => x.person === p);
      if (already) return { ok: true, already: true, first_name: p.first, time: already.time, food_choice: already.food };
      pending = { person: p, kind: p.type === 'visitor' ? 'visitor' : 'member', changes: {} };
      return payload();
    },
    details(b) {
      if (!pending && !newVisitor) return fail('expired', 'That took a little too long. Please start again.');
      const f = visitorFields(b);
      if (f.ok === false) return f;
      if (newVisitor) { pending = { isNew: f, kind: 'visitor', changes: {} }; newVisitor = false; } else pending.changes = f;
      return payload();
    },
    contact(b) {
      if (!pending) return fail('expired', 'That took a little too long. Please start again.');
      const c = contactFields(b);
      if (c.ok === false) return c;
      Object.assign(pending.changes, c);
      return payload();
    },
    complete(b) {
      if (!pending) return fail('expired', 'Please start again.');
      if (!b.agree) return fail('agree', 'Please tick the box to agree to the health and safety statement.');
      let p = pending.person;
      if (pending.isNew) { p = Object.assign({ id: people.length + 1, type: 'visitor' }, pending.isNew); people.push(p); } else Object.assign(p, pending.changes);
      const s = MODES[mode];
      const food = b.food_id ? s.food[b.food_id - 1] || '' : '';
      const time = now();
      signins.push({ person: p, mode, time, food, out: '' });
      pending = null;
      return { ok: true, first_name: p.first, time, food_choice: food, email: b.email && validEmail(p.email || '') ? 'sent' : '' };
    },
    signout(b) {
      const first = norm(b.first_name), t = tail(b.postcode);
      if (!first || t.length !== 3) return fail('input', 'Please enter your first name and the last 3 characters of your postcode.');
      const found = people.filter((p) => norm(p.first) === first && tail(p.postcode) === t);
      if (!found.length) return fail('not_found', "Sorry, we couldn't find you. Please check your first name and postcode, or ask a volunteer.");
      const rows = open().filter((x) => found.includes(x.person));
      if (!rows.length) return fail('not_in', 'You are not signed in at the moment, so there is nothing to sign out. Thank you!');
      if (new Set(rows.map((r) => r.person)).size > 1) return fail('ambiguous', 'More than one person matches those details. Please ask a volunteer to sign you out.');
      const out = now();
      rows.forEach((r) => { r.out = out; });
      return { ok: true, first_name: rows[0].person.first, time_in: rows[0].time, time_out: out };
    },
    cancel() { pending = null; newVisitor = false; return { ok: true }; },
  };

  window.fetch = (url, opts) => {
    const action = new URL(url, location.href).searchParams.get('action');
    const body = opts && opts.body ? JSON.parse(opts.body) : {};
    const answer = (handlers[action] || (() => fail('unknown', 'Unknown action')))(body);
    return new Promise((resolve) => setTimeout(() => resolve({ json: () => Promise.resolve(answer) }), 120));
  };

  document.addEventListener('DOMContentLoaded', () => {
    // Preview controls along the bottom.
    document.querySelectorAll('#pv [data-m]').forEach((b) => b.addEventListener('click', () => {
      document.querySelectorAll('#pv [data-m]').forEach((x) => x.classList.toggle('on', x === b));
      mode = b.dataset.m;
      pending = null;
      const c = document.querySelector('[data-cancel]');
      if (c) c.click();
    }));
    // Admin button: the saved admin pages (in the committee overview, they open in the whole window).
    const admin = document.querySelector('a.admin-link');
    if (admin) admin.addEventListener('click', (e) => {
      e.preventDefault();
      const inFrame = window.parent !== window;
      try { sessionStorage.setItem('pvBack', inFrame ? 'index.html#volunteers' : 'kiosk.html'); } catch (err) { /* ignore */ }
      try { (inFrame ? window.parent : window).location.href = 'admin/login.html'; } catch (err) { window.location.href = 'admin/login.html'; }
    });
  });
})();
