// Kiosk screens. Start: Member / Visitor / Sign out.
// Sign in: name and postcode -> (new visitor details) -> (food) -> health and safety -> done.
// Sign out: name and postcode -> done.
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
    visitor: { title: 'Visitor sign in', lead: 'Welcome! Please enter your details.', go: 'Next' },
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

  async function refresh() {
    try {
      status = await api('status');
    } catch (e) {
      return; // keep the last state if the network blips
    }
    $('demo-banner').hidden = !status.demo;
    $('site-name').textContent = status.site_name;
    $('hs-title').textContent = status.hs_title;
    $('hs-text').textContent = status.hs_text;
    paintHome();
    const where = current();
    // Sign-in has closed part-way through: back to the start (signing out still works).
    if (!status.open && (where === 's-new' || where === 's-food' || where === 's-hs' || (where === 's-login' && mode !== 'signout'))) reset();
  }

  function reset() {
    person = null; foodId = null;
    $('f-login').reset();
    $('f-new').reset();
    $('login-error').textContent = '';
    $('new-error').textContent = '';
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
    if (pc.length !== 3) { $('login-error').textContent = 'Please enter the last 3 characters of your postcode.'; $('pc').focus(); return; }
    btn.disabled = true;
    try {
      if (mode === 'signout') {
        const r = await api('signout', { first_name: first, postcode: pc });
        if (!r.ok) { $('login-error').textContent = r.message || 'Sorry, something went wrong.'; return; }
        document.activeElement && document.activeElement.blur();
        person = r;
        done('Goodbye, ' + r.first_name + '. You are signed out.', 'You signed in at ' + r.time_in + ' and out at ' + r.time_out + '. Thank you for coming!', '', 'out');
        return;
      }
      const r = await api('lookup', { first_name: first, postcode: pc, kind: mode });
      if (!r.ok) {
        if (r.error === 'new_visitor') {
          document.activeElement && document.activeElement.blur();
          person = { first_name: r.first_name };
          show('s-new');
          $('last').focus();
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
      next();
    } catch (e) {
      $('login-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
    } finally {
      btn.disabled = false;
    }
  });
  $('pc').addEventListener('input', (e) => { e.target.value = e.target.value.toUpperCase(); });

  // New visitor details
  $('f-new').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const btn = ev.target.querySelector('button');
    $('new-error').textContent = '';
    if (!$('last').value.trim()) { $('new-error').textContent = 'Please enter your surname.'; $('last').focus(); return; }
    btn.disabled = true;
    try {
      const r = await api('register', {
        last_name: $('last').value.trim(), emergency_name: $('ename').value.trim(), emergency_phone: $('ephone').value.trim(),
      });
      if (!r.ok) {
        $('new-error').textContent = r.message || 'Sorry, something went wrong.';
        if (r.error === 'expired' || r.error === 'closed') setTimeout(cancel, 3000);
        return;
      }
      document.activeElement && document.activeElement.blur();
      person = r;
      next();
    } catch (e) {
      $('new-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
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
        'Signed in at ' + r.time + '.' + (r.food_choice ? ' Enjoy your ' + r.food_choice.toLowerCase() + '!' : '') +
        ' Please remember to sign out when you leave.', emailNote);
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
    show('s-done');
    let left = (status && status.reset_seconds) || 10;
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
