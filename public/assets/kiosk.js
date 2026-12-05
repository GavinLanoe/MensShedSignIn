// Kiosk sign-in screens: login -> (food) -> health and safety -> done.
(function () {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const IDLE_MS = 90 * 1000;     // go back to the start after 90 s without a touch
  let status = null;
  let person = null;             // answer from lookup
  let foodId = null;
  let idleTimer = null;
  let doneTimer = null;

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
    const where = current();
    if (!status.open) {
      if (where !== 's-done') {
        $('closed-next').textContent = status.next
          ? 'The next session is ' + status.next.name + ', ' + status.next.when + ' (' + status.next.date + ').'
          : '';
        person = null;
        show('s-closed');
      }
      return;
    }
    $('session-name').textContent = status.session.name + ', ' + status.session.start + ' to ' + status.session.end;
    if (where === 's-closed' || where === '') reset();
  }

  function reset() {
    person = null; foodId = null;
    $('f-login').reset();
    $('login-error').textContent = '';
    $('hs-error').textContent = '';
    $('agree').checked = false;
    $('want-email').checked = false;
    $('email-address').value = '';
    $('email-address').hidden = true;
    if (status && !status.open) { show('s-closed'); return; }
    show('s-login');
  }

  function cancel() {
    if (person) api('cancel', {}).catch(() => {});
    reset();
    refresh();
  }

  // Step 1
  $('f-login').addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const btn = ev.target.querySelector('button');
    const first = $('first').value.trim();
    const pc = $('pc').value.replace(/\s+/g, '').toUpperCase();
    $('login-error').textContent = '';
    if (!first) { $('login-error').textContent = 'Please enter your first name.'; $('first').focus(); return; }
    if (pc.length !== 3) { $('login-error').textContent = 'Please enter the last 3 characters of your postcode.'; $('pc').focus(); return; }
    btn.disabled = true;
    try {
      const r = await api('lookup', { first_name: first, postcode: pc });
      if (!r.ok) {
        $('login-error').textContent = r.message || 'Sorry, something went wrong.';
        if (r.error === 'closed') refresh();
        return;
      }
      document.activeElement && document.activeElement.blur();
      person = r;
      if (r.already) {
        done('You are already signed in, ' + r.first_name + '!',
          'You signed in today at ' + r.time + (r.food_choice ? ' and chose ' + r.food_choice.toLowerCase() : '') + '.', '');
        return;
      }
      if (r.food && r.food.length) showFood(r.food); else showHs();
    } catch (e) {
      $('login-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
    } finally {
      btn.disabled = false;
    }
  });
  $('pc').addEventListener('input', (e) => { e.target.value = e.target.value.toUpperCase(); });

  // Step 2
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

  // Step 3
  function showHs() {
    const canEmail = person && person.mail_enabled;
    $('email-block').hidden = !canEmail;
    if (canEmail) {
      $('email-label').textContent = person.has_email
        ? 'Email me a confirmation (to ' + person.email_masked + ')'
        : 'Email me a confirmation';
    }
    show('s-hs');
  }
  $('want-email').addEventListener('change', (e) => {
    const needAddress = e.target.checked && person && !person.has_email;
    $('email-address').hidden = !needAddress;
    if (needAddress) $('email-address').focus();
  });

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
        email_address: $('email-address').value.trim(),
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
        'Signed in at ' + r.time + '.' + (r.food_choice ? ' Enjoy your ' + r.food_choice.toLowerCase() + '!' : ''), emailNote);
    } catch (e) {
      $('hs-error').textContent = 'Could not reach the server. Please try again, or ask a volunteer.';
    } finally {
      btn.disabled = false;
    }
  });

  function done(title, detail, emailNote) {
    $('done-title').textContent = title;
    $('done-detail').textContent = detail;
    $('done-email').textContent = emailNote;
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
      if (where === 's-food' || where === 's-hs' || (where === 's-login' && ($('first').value || $('pc').value))) cancel();
    }, IDLE_MS);
  }
  ['touchstart', 'mousedown', 'keydown', 'input'].forEach((ev) => document.addEventListener(ev, poke, { passive: true }));

  tickClock();
  setInterval(tickClock, 10 * 1000);
  refresh().then(() => { if (!current()) reset(); });
  setInterval(refresh, 30 * 1000);
})();
