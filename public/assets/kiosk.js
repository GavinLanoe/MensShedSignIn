// Kiosk screens. Start: Member / Visitor / Sign out.
// Member: first name + last 3 of postcode -> (food) -> health and safety (check emergency contact) -> done.
// Visitor: first name + full postcode -> check details (returning) or fill them in (new) -> (food) -> visitors' health and safety -> done.
// Sign out: first name + last 3 of postcode -> done.
(function () {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const IDLE_MS = 90 * 1000;     // go back to the start after 90 s without a touch
  let status = null;
  let mode = 'member';           // member | visitor | signout
  let person = null;             // answer from lookup or register
  let foodId = null;
  let idleTimer = null;
  let doneTimer = null;

  const MODES = {
    member: { title: 'Member sign in', lead: 'Welcome back! Please enter your details.', go: 'Sign in' },
    visitor: { title: 'Visitor sign in', lead: 'Welcome! If you have visited before, we will find your details.', go: 'Next' },
    signout: { title: 'Sign out', lead: 'Leaving? Please enter the same details you signed in with.', go: 'Sign out' },
  };

  async function api(action, body) {
    const opts = body
      ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ action }, body)), credentials: 'same-origin' }
      : { credentials: 'same-origin' };
    const res = await fetch('api.php?action=' + action, opts);
    let data = null;
    try { data = await res.json(); } catch (e) { /* ignore */ }
    if (!data) throw new Error('Bad answer from server');
    return data;
  }

  function show(id) {
    document.querySelectorAll('.screen').forEach((s) => { s.hidden = s.id !== id; });
    paintCommittee(id);
    clearTimeout(doneTimer);
    document.querySelectorAll('.who').forEach((el) => { el.textContent = person ? person.first_name : ''; });
    window.scrollTo(0, 0);
  }

  function current() {
    const s = document.querySelector('.screen:not([hidden])');
    return s ? s.id : '';
  }

  function tickClock() {
    const d = new Date();
    $('clock').textContent = d.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' }) +
      '  ' + d.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
  }

  function paintHome() {
    if (!status) return;
    $('home-open').hidden = !status.open;
    $('home-closed').hidden = status.open;
    $('session-name').textContent = status.open ? status.label : '';
    $('closed-next').textContent = !status.open && status.next
      ? 'The next session is ' + status.next.name + ', ' + status.next.when + ' (' + status.next.date + ').'
      : '';
  }

  // The bar of committee members in the building: on the start and thank-you screens only.
  let committeeKey = '';
  function paintCommittee(where) {
    const list = (status && status.committee) || [];
    const key = JSON.stringify(list);
    if (key !== committeeKey) {
      committeeKey = key;
      const ul = $('committee-list');
      ul.textContent = '';
      list.forEach((c) => {
        const li = document.createElement('li');
        const face = document.createElement('span');
        face.className = 'face';
        if (c.photo) {
          const img = document.createElement('img');
          img.alt = '';
          img.src = c.photo;
          img.onerror = () => { img.remove(); face.textContent = c.first_name.charAt(0); };
          face.appendChild(img);
        } else {
          face.textContent = c.first_name.charAt(0);
        }
        const name = document.createElement('b');
        name.textContent = c.first_name;
        li.append(face, name);
        ul.appendChild(li);
      });
    }
    where = where || current();
    $('committee').hidden = !list.length || (where !== 's-home' && where !== 's-done');
  }

  async function refresh() {
    try {
      status = await api('status');
    } catch (e) {
      return; // keep the last state if the network blips
    }
    $('demo-banner').hidden = !status.demo;
    $('site-name').textContent = status.site_name;
    paintHome();
    paintCommittee();
    const where = current();
    // Sign-in has closed part-way through: back to the start (signing out still works).
    if (!status.open && (where === 's-vcheck' || where === 's-vform' || where === 's-contact' || where === 's-food' || where === 's-hs' || (where === 's-login' && mode !== 'signout'))) reset();
  }

  function reset() {
    person = null; foodId = null;
    $('f-login').reset();
    $('f-vform').reset();
    $('f-contact').reset();
    $('login-error').textContent = '';
    $('vform-error').textContent = '';
    $('contact-error').textContent = '';
    $('hs-error').textContent = '';
    $('agree').checked = false;
    $('want-email').checked = false;
    paintHome();
    show('s-home');
  }

  function cancel() {
    api('cancel', {}).catch(() => {});
    reset();
    refresh();
  }

  // Start screen
  document.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => {
    mode = b.dataset.mode;
    const m = MODES[mode];
    $('f-login').reset();
    $('login-error').textContent = '';
    $('login-title').textContent = m.title;
    $('login-lead').textContent = m.lead;
    $('login-go').textContent = m.go;
    const full = mode === 'visitor';
    $('pc').maxLength = full ? 9 : 4;
    $('pc').classList.toggle('full', full);
    $('pc-label').textContent = full ? 'Your postcode' : 'Last 3 characters of your postcode';
    $('pc-hint').innerHTML = full ? 'All of it, for example <b>GY1 2AB</b>.' : 'For example, if your postcode is GY1 <b>2AB</b>, enter <b>2AB</b>.';
    document.body.dataset.mode = mode;
    show('s-login');
    $('first').focus();
  }));

  // Name and postcode
  $('f-login').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const btn = $('login-go');
    const first = $('first').value.trim();
    const pc = $('pc').value.replace(/\s+/g, '').toUpperCase();
    $('login-error').textContent = '';
    if (!first) { $('login-error').textContent = 'Please enter your first name.'; $('first').focus(); return; }
    if (mode === 'visitor' && pc.length < 5) { $('login-error').textContent = 'Please enter your full postcode, for example GY1 2AB.'; $('pc').focus(); return; }
    if (mode !== 'visitor' && pc.length !== 3) { $('login-error').textContent = 'Please enter the last 3 characters of your postcode.'; $('pc').focus(); return; }
    btn.disabled = true;
    try {
      if (mode === 'signout') {
        const r = await api('signout', { first_name: first, postcode: pc });
        if (!r.ok) { $('login-error').textContent = r.message || 'Sorry, something went wrong.'; return; }
        document.activeElement && document.activeElement.blur();
        person = r;
        done('Goodbye, ' + r.first_name + '. You are signed out.', 'You signed in at ' + r.time_in + ' and out at ' + r.time_out + '. Thank you for coming!', '', 'out');
        refresh(); // the committee bar may have changed
        return;
      }
      const r = await api('lookup', { first_name: first, postcode: pc, kind: mode });
      if (!r.ok) {
        if (r.error === 'new_visitor') {
          document.activeElement && document.activeElement.blur();
          person = { first_name: r.first_name };
          showVform(true, { first_name: r.first_name, postcode: r.postcode });
          return;
        }
        $('login-error').textContent = r.message || 'Sorry, something went wrong.';
        if (r.error === 'closed') refresh();
        return;
      }
      document.activeElement && document.activeElement.blur();
      person = r;
      if (r.already) {
        done('You are already signed in, ' + r.first_name + '!',
          'You signed in today at ' + r.time + (r.food_choice ? ' and chose ' + r.food_choice.toLowerCase() : '') + '. Please remember to sign out when you leave.', '');
        return;
      }
      if (r.kind === 'visitor') showVcheck(); else next();
    } catch (e) {
      $('login-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
    } finally {
      btn.disabled = false;
    }
  });
  $('pc').addEventListener('input', (e) => { e.target.value = e.target.value.toUpperCase(); });

  // Returning visitor: check the details
  function showVcheck() {
    const d = person.details, c = person.contact;
    const rows = [['Name', d.name], ['Email', d.email || 'None given'], ['Address', d.address], ['Postcode', d.postcode],
      ['Emergency contact', c.name ? c.name + ', ' + c.phone : 'None given']];
    const dl = $('vcheck-list');
    dl.innerHTML = '';
    rows.forEach(([k, v]) => {
      const dt = document.createElement('dt'); dt.textContent = k;
      const dd = document.createElement('dd'); dd.textContent = v || '–';
      dl.append(dt, dd);
    });
    show('s-vcheck');
  }
  $('vcheck-yes').addEventListener('click', () => {
    // Visitors must have an emergency contact; ask if it's missing.
    if (!person.contact.name || !person.contact.phone) showVform(false, null); else next();
  });
  $('vcheck-change').addEventListener('click', () => showVform(false, null));

  // Visitor details form (new, or correcting)
  function showVform(isNew, start) {
    const d = start || Object.assign({}, person.details, { ename: person.contact.name, ephone: person.contact.phone });
    $('vform-title').textContent = isNew ? 'Welcome! Please tell us about yourself' : 'Your details';
    $('vform-lead').textContent = isNew
      ? 'We keep these details so that next time you only need to check them.'
      : 'Please correct anything that has changed, then press Next.';
    $('v-first').value = d.first_name || '';
    $('v-last').value = d.last_name || '';
    $('v-email').value = d.email || '';
    $('v-address').value = d.address || '';
    $('v-postcode').value = d.postcode || '';
    $('v-ename').value = d.ename || '';
    $('v-ephone').value = d.ephone || '';
    $('vform-error').textContent = '';
    show('s-vform');
    $(isNew ? 'v-last' : 'v-first').focus();
  }
  $('f-vform').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const btn = ev.target.querySelector('button');
    $('vform-error').textContent = '';
    btn.disabled = true;
    try {
      const r = await api('details', {
        first_name: $('v-first').value.trim(), last_name: $('v-last').value.trim(), email: $('v-email').value.trim(),
        address: $('v-address').value.trim(), postcode: $('v-postcode').value.trim(),
        emergency_name: $('v-ename').value.trim(), emergency_phone: $('v-ephone').value.trim(),
      });
      if (!r.ok) {
        $('vform-error').textContent = r.message || 'Sorry, something went wrong.';
        if (r.error === 'expired' || r.error === 'closed') setTimeout(cancel, 3000);
        return;
      }
      document.activeElement && document.activeElement.blur();
      person = r;
      next();
    } catch (e) {
      $('vform-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
    } finally {
      btn.disabled = false;
    }
  });
  $('v-postcode').addEventListener('input', (e) => { e.target.value = e.target.value.toUpperCase(); });

  // Emergency contact (members check it on the health and safety screen)
  $('contact-edit').addEventListener('click', () => {
    $('c-name').value = person.contact.name || '';
    $('c-phone').value = person.contact.phone || '';
    $('contact-error').textContent = '';
    show('s-contact');
    $('c-name').focus();
  });
  $('contact-back').addEventListener('click', () => showHs());
  $('f-contact').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const btn = ev.target.querySelector('button');
    $('contact-error').textContent = '';
    btn.disabled = true;
    try {
      const r = await api('contact', { emergency_name: $('c-name').value.trim(), emergency_phone: $('c-phone').value.trim() });
      if (!r.ok) {
        $('contact-error').textContent = r.message || 'Sorry, something went wrong.';
        if (r.error === 'expired' || r.error === 'closed') setTimeout(cancel, 3000);
        return;
      }
      document.activeElement && document.activeElement.blur();
      person = r;
      showHs();
    } catch (e) {
      $('contact-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
    } finally {
      btn.disabled = false;
    }
  });

  function next() {
    if (person.food && person.food.length) showFood(person.food); else showHs();
  }

  // Food
  function showFood(options) {
    const box = $('food-choices');
    box.innerHTML = '';
    options.concat([{ id: 0, name: 'No food for me today, thanks' }]).forEach((o) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'choice' + (o.id ? '' : ' none');
      b.textContent = o.name;
      b.addEventListener('click', () => { foodId = o.id || null; showHs(); });
      box.appendChild(b);
    });
    show('s-food');
  }

  // Health and safety (and the email offer, only for people with an email address on their record)
  function showHs() {
    $('hs-title').textContent = person.hs_title;
    $('hs-text').textContent = person.hs_text;
    // Members check their emergency contact here (visitors have just checked all their details).
    $('contact-box').hidden = person.kind === 'visitor';
    const c = person.contact;
    $('contact-show').textContent = c.name || c.phone ? (c.name || '(no name)') + (c.phone ? ', ' + c.phone : '') : 'None recorded. Please add one.';
    $('contact-box').classList.toggle('missing', !(c.name && c.phone));
    const canEmail = !!(person && person.can_email);
    $('email-block').hidden = !canEmail;
    if (canEmail) $('email-label').textContent = 'Email me a confirmation (to ' + person.email_masked + ')';
    show('s-hs');
  }

  $('confirm').addEventListener('click', async (ev) => {
    const btn = ev.currentTarget;
    $('hs-error').textContent = '';
    if (!$('agree').checked) { $('hs-error').textContent = 'Please tick the box to say you agree.'; return; }
    btn.disabled = true;
    try {
      const r = await api('complete', {
        agree: true,
        food_id: foodId,
        email: $('want-email').checked && !$('email-block').hidden,
      });
      if (!r.ok) {
        $('hs-error').textContent = r.message || 'Sorry, something went wrong.';
        if (r.error === 'expired' || r.error === 'closed') setTimeout(cancel, 3000);
        return;
      }
      let emailNote = '';
      if (r.email === 'sent') emailNote = 'We have emailed you a confirmation.';
      else if (r.email === 'not_sent') emailNote = 'Sorry, we could not send your email this time, but you are signed in.';
      done('Thank you, ' + r.first_name + '. You are signed in!',
        'Signed in at ' + r.time + '.' + (r.food_choice ? ' Enjoy your ' + r.food_choice.toLowerCase() + '!' : ''), emailNote, 'in');
      refresh(); // the committee bar may have changed
    } catch (e) {
      $('hs-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
    } finally {
      btn.disabled = false;
    }
  });

  function done(title, detail, emailNote, kind) {
    $('done-title').textContent = title;
    $('done-detail').textContent = detail;
    $('done-email').textContent = emailNote;
    $('s-done').classList.toggle('out', kind === 'out');
    $('done-remind').hidden = kind !== 'in';
    show('s-done');
    // After signing in, the confirmation stays up for at least 15 seconds.
    let left = Math.max(kind === 'in' ? 15 : 3, (status && status.reset_seconds) || 15);
    const count = () => {
      $('done-count').textContent = 'This screen will clear in ' + left + ' second' + (left === 1 ? '' : 's') + '.';
      if (left-- <= 0) { cancel(); return; }
      doneTimer = setTimeout(count, 1000);
    };
    count();
  }

  document.querySelectorAll('[data-cancel]').forEach((b) => b.addEventListener('click', cancel));

  // Go back to the start if someone walks away part-way through.
  function poke() {
    clearTimeout(idleTimer);
    idleTimer = setTimeout(() => {
      const where = current();
      if (where !== 's-home' && where !== 's-done') cancel();
    }, IDLE_MS);
  }
  ['touchstart', 'mousedown', 'keydown', 'input'].forEach((ev) => document.addEventListener(ev, poke, { passive: true }));

  tickClock();
  setInterval(tickClock, 10 * 1000);
  refresh().then(() => { if (!current()) reset(); });
  setInterval(refresh, 30 * 1000);
})();
