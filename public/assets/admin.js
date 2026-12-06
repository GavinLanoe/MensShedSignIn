// Ask before removing things; show the right "send on" box for weekly or monthly reports.
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-confirm]');
  if (b && !window.confirm(b.getAttribute('data-confirm'))) e.preventDefault();
});
document.querySelectorAll('select[data-freq]').forEach(function (sel) {
  var form = sel.closest('form');
  function update() {
    var monthly = sel.value === 'monthly';
    form.querySelectorAll('[data-weekly]').forEach(function (l) { l.hidden = monthly; l.querySelector('select').disabled = monthly; });
    form.querySelectorAll('[data-monthly]').forEach(function (l) { l.hidden = !monthly; l.querySelector('input').disabled = !monthly; });
  }
  sel.addEventListener('change', update);
  update();
});

// Opened from the lobby sign-in screen: if nobody touches the page, warn, then sign out and go back to the sign-in screen.
(function () {
  var idle = parseInt(document.body.getAttribute('data-kiosk-idle') || '0', 10);
  if (!idle) return;
  var note = document.getElementById('kiosk-note');
  var countEl = document.getElementById('kiosk-count');
  var warnFor = 15, timer = null, tick = null;
  function leave() {
    var f = document.getElementById('logout');
    if (f) f.submit(); else window.location.href = '../';
  }
  function warn() {
    var left = warnFor;
    note.hidden = false;
    countEl.textContent = left;
    tick = setInterval(function () {
      left--;
      countEl.textContent = left;
      if (left <= 0) { clearInterval(tick); leave(); }
    }, 1000);
  }
  function reset() {
    clearTimeout(timer); clearInterval(tick);
    note.hidden = true;
    timer = setTimeout(warn, Math.max(5, idle - warnFor) * 1000);
  }
  ['touchstart', 'mousedown', 'keydown', 'input', 'scroll'].forEach(function (ev) {
    document.addEventListener(ev, reset, { passive: true, capture: true });
  });
  document.getElementById('kiosk-stay').addEventListener('click', reset);
  reset();
})();

// Who's here: reveal one person's emergency contact, or everyone's; print the list.
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-reveal]');
  if (b) {
    var row = document.getElementById(b.getAttribute('data-reveal'));
    if (row) {
      row.hidden = !row.hidden;
      b.setAttribute('aria-expanded', row.hidden ? 'false' : 'true');
      b.textContent = row.hidden ? 'Emergency contact' : 'Hide contact';
    }
  }
  if (e.target.closest('[data-print]')) window.print();
  var all = e.target.closest('#show-all-contacts');
  if (all) {
    var showing = all.getAttribute('data-showing') === '1';
    document.querySelectorAll('[data-reveal]').forEach(function (btn) {
      var row = document.getElementById(btn.getAttribute('data-reveal'));
      if (row) row.hidden = showing;
      btn.setAttribute('aria-expanded', showing ? 'false' : 'true');
      btn.textContent = showing ? 'Emergency contact' : 'Hide contact';
    });
    all.setAttribute('data-showing', showing ? '0' : '1');
    all.textContent = showing ? 'Show all emergency contacts' : 'Hide all emergency contacts';
  }
});
