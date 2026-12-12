// Admin pages in the previews: joins up the saved copies so they can be clicked through like the real thing. Nothing is saved.
// Built by preview/build.js.
(function () {
  'use strict';
  var MAP = window.PREVIEW_MAP || {};
  var HERE = window.PREVIEW_KEY || '';
  var KIOSK = '../kiosk.html';
  try { if (sessionStorage.getItem('pvBack')) KIOSK = '../' + sessionStorage.getItem('pvBack'); } catch (e) { /* ignore */ }

  function keyOf(search) {
    var q = new URLSearchParams(search);
    if (q.get('from') === 'kiosk') q.delete('from');
    q.delete('csrf');
    if (!q.get('p')) q.set('p', 'dashboard');
    var pairs = [];
    q.forEach(function (v, k) { if (v !== '' && !(k === 'session' && v === '0')) pairs.push([k, v]); });
    pairs.sort(function (a, b) { return a[0] === 'p' ? -1 : b[0] === 'p' ? 1 : a[0].localeCompare(b[0]); });
    return pairs.map(function (x) { return x[0] + '=' + x[1]; }).join('&');
  }
  function without(key, names) {
    return key.split('&').filter(function (kv) { return names.indexOf(kv.split('=')[0]) < 0; }).join('&');
  }

  var toastEl = null, toastTimer = null;
  function toast(msg) {
    if (!toastEl) { toastEl = document.createElement('div'); toastEl.className = 'pv-toast'; toastEl.setAttribute('role', 'status'); document.body.appendChild(toastEl); }
    toastEl.textContent = msg;
    toastEl.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.classList.remove('show'); }, 4200);
  }
  function open(key) {
    if (MAP[key]) { window.location.href = MAP[key]; return true; }
    return false;
  }

  // Banner
  var banner = document.createElement('div');
  banner.className = 'pv-banner';
  banner.textContent = HERE === 'login'
    ? 'Preview: any username and password will do. In the real system the volunteers have their own.'
    : 'Preview with pretend data, as at ' + (window.PREVIEW_DATE || 'today') + '. You can look around, but nothing you change is saved.';
  document.body.insertBefore(banner, document.body.firstChild);

  // Links between admin pages
  window.addEventListener('click', function (e) {
    var confirmBtn = e.target.closest('[data-confirm]');
    if (confirmBtn) {
      e.preventDefault(); e.stopPropagation();
      toast('In the real system this asks “' + confirmBtn.getAttribute('data-confirm') + '” first. Nothing is changed in the preview.');
      return;
    }
    var a = e.target.closest('a[href]');
    if (!a) return;
    var href = a.getAttribute('href');
    if (href === '../kiosk.html') { e.preventDefault(); window.location.href = KIOSK; return; }
    if (href.indexOf('./') !== 0 && href.indexOf('?') !== 0) return;
    e.preventDefault();
    var search = href.slice(href.indexOf('?'));
    if (/csv=1/.test(search)) { toast('In the real system this downloads the figures as a spreadsheet (CSV) file.'); return; }
    if (href === './' || href === './?') { open('p=dashboard'); return; }
    var key = keyOf(search);
    if (!open(key) && !open(without(key, ['from', 'to']))) toast('That page is not part of the preview.');
  }, true);

  // Forms
  window.addEventListener('submit', function (e) {
    var form = e.target;
    e.preventDefault(); e.stopPropagation();
    if (form.id === 'logout') { window.location.href = KIOSK; return; }
    if (HERE === 'login') { open('p=dashboard'); return; }
    var method = (form.getAttribute('method') || 'get').toLowerCase();
    if (method === 'get') {
      var params = new URLSearchParams(new FormData(form));
      // Visitors search: filter the list on this page.
      if (params.get('p') === 'members' && params.get('q')) {
        var term = params.get('q').toLowerCase(), shown = 0;
        document.querySelectorAll('main table tbody tr').forEach(function (tr) {
          var hit = tr.textContent.toLowerCase().indexOf(term) >= 0;
          tr.hidden = !hit; if (hit) shown++;
        });
        toast(shown + (shown === 1 ? ' person matches' : ' people match') + ' “' + params.get('q') + '”.');
        return;
      }
      var key = keyOf('?' + params.toString());
      if (open(key) || open(without(key, ['from', 'to']))) return;
      toast('The preview has the main report views; that exact combination is not included.');
      return;
    }
    var submitter = e.submitter;
    var hidden = form.querySelector('input[name=action]');
    var action = (submitter && submitter.name === 'action' && submitter.value) || (hidden && hidden.value) || '';
    var idField = form.querySelector('input[name=id]');
    var m = HERE.match(/^p=session&id=(\d+)/);
    if (action === 'report_preview' && m && open('post:session:' + m[1] + ':report_preview')) return;
    if (action === 'preview' && idField && open('post:schedules:' + idField.value + ':preview')) return;
    var messages = {
      report_send: 'In the real system this emails the report now.',
      send_now: 'In the real system this emails the report now.',
      run: 'In the real system this sends any reports that are due.',
      mail_test: 'In the real system this sends a test email.',
      manual: 'In the real system this signs the person in.',
      signout: 'In the real system this signs the person out.',
      signout_all: 'In the real system this signs everyone out.',
      extra_start: 'In the real system this starts an extra session.',
      extra_end: 'In the real system this ends the extra session.',
      membership: 'In the real system this saves the membership secretary\'s address.',
      screen: 'In the real system this saves who they are in People and their photo for the lobby screen.',
    };
    toast((messages[action] || 'In the real system this would be saved.') + ' Nothing is changed in the preview.');
  }, true);
})();
