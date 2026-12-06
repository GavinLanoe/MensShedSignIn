// On-screen keyboard for the touch screen. Switched on by <body data-osk>.
// Appears when a text box gets focus; types into it as if from a real keyboard (fires "input" events).
(function () {
  'use strict';
  if (!document.body.hasAttribute('data-osk')) return;

  var TEXT_TYPES = ['text', 'email', 'password', 'search', 'tel', 'url', 'number'];
  var DIGITS = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '0'];
  var LAYOUTS = {
    letters: [
      DIGITS,
      ['q', 'w', 'e', 'r', 't', 'y', 'u', 'i', 'o', 'p'],
      ['a', 's', 'd', 'f', 'g', 'h', 'j', 'k', 'l', "'"],
      ['{shift}', 'z', 'x', 'c', 'v', 'b', 'n', 'm', '-', '{bksp}'],
    ],
    symbols: [
      DIGITS,
      ['@', '#', '£', '&', '_', '(', ')', '/', '+', '='],
      ['!', '?', ':', ';', '"', '*', '%', '€', '$', '~'],
      ['{abc}', ',', '.', '<', '>', '[', ']', '\\', '|', '{bksp}'],
    ],
    numeric: [['1', '2', '3'], ['4', '5', '6'], ['7', '8', '9'], ['-', '0', '{bksp}']],
    phone: [['1', '2', '3'], ['4', '5', '6'], ['7', '8', '9'], ['+', '0', '{bksp}']],
  };
  var LABELS = { '{shift}': '⇧ Shift', '{bksp}': '⌫', '{sym}': '?123', '{abc}': 'ABC', '{space}': 'Space', '{hide}': 'Hide ⌄', '{dotcom}': '.com' };

  var kb = document.createElement('div');
  kb.className = 'osk';
  kb.hidden = true;
  kb.setAttribute('role', 'group');
  kb.setAttribute('aria-label', 'On-screen keyboard');
  document.body.appendChild(kb);

  var target = null, layer = 'letters', shift = false, caps = false, lastShift = 0, repeat = null;

  function eligible(el) {
    if (!el || el.disabled || el.readOnly) return false;
    if (el.tagName === 'TEXTAREA') return true;
    return el.tagName === 'INPUT' && TEXT_TYPES.indexOf((el.getAttribute('type') || 'text').toLowerCase()) >= 0;
  }
  function isVisible(el) { return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length); }
  function fields() {
    var scope = (target && target.form) || document;
    return Array.prototype.filter.call(scope.querySelectorAll('input, textarea'), function (el) { return eligible(el) && isVisible(el); });
  }
  function nextField() {
    var f = fields(), i = f.indexOf(target);
    return i >= 0 && i < f.length - 1 ? f[i + 1] : null;
  }
  function submitButton() {
    var form = target && target.form;
    return form ? form.querySelector('button:not([type=button]):not([formnovalidate]), input[type=submit]') : null;
  }
  function enterLabel() {
    if (!target) return 'Enter';
    if (target.tagName === 'TEXTAREA') return 'New line ↵';
    if (nextField()) return 'Next →';
    var b = submitButton();
    return b ? (b.textContent || b.value || 'Go').trim().slice(0, 18) + ' ↵' : 'Done ✓';
  }
  function upper() {
    if (!target) return false;
    var ac = (target.getAttribute('autocapitalize') || '').toLowerCase();
    if (ac === 'characters') return true;
    return shift || caps;
  }
  function autoShift() {
    if (!target || caps) return;
    var ac = (target.getAttribute('autocapitalize') || '').toLowerCase();
    var v = target.value;
    shift = ac === 'words' && (v === '' || /[\s-]$/.test(v));
  }

  function key(k) {
    var b = document.createElement('button');
    b.type = 'button';
    b.tabIndex = -1;
    b.className = 'osk-key' + (k.charAt(0) === '{' ? ' osk-fn osk-' + k.slice(1, -1) : '');
    b.dataset.k = k;
    if (k === '{enter}') b.textContent = enterLabel();
    else if (LABELS[k]) b.textContent = LABELS[k];
    else b.textContent = upper() ? k.toUpperCase() : k;
    if (k === '{shift}' && (shift || caps)) b.classList.add('on');
    if (k === '{shift}' && caps) b.textContent = '⇪ Caps';
    return b;
  }
  function render() {
    if (!target) return;
    var phone = target.hasAttribute('data-osk-phone');
    var numeric = phone || (target.getAttribute('type') || '') === 'number';
    var email = (target.getAttribute('type') || '') === 'email';
    var rows = (phone ? LAYOUTS.phone : numeric ? LAYOUTS.numeric : LAYOUTS[layer]).map(function (r) { return r.slice(); });
    if (phone) rows.push(['{space}', '{hide}', '{enter}']);
    else if (numeric) rows.push(['{hide}', '{enter}']);
    else rows.push(email
      ? [layer === 'letters' ? '{sym}' : '{abc}', '@', '{space}', '.', '{dotcom}', '{enter}', '{hide}']
      : [layer === 'letters' ? '{sym}' : '{abc}', ',', '{space}', '.', '{enter}', '{hide}']);
    kb.innerHTML = '';
    kb.classList.toggle('osk-numeric', numeric);
    rows.forEach(function (r) {
      var row = document.createElement('div');
      row.className = 'osk-row';
      r.forEach(function (k) { row.appendChild(key(k)); });
      kb.appendChild(row);
    });
  }

  function insert(text) {
    var el = target;
    var start = null, end = null;
    try { start = el.selectionStart; end = el.selectionEnd; } catch (e) { /* email and number boxes have no caret position */ }
    if (start === null || start === undefined) { start = end = el.value.length; }
    var max = el.maxLength > 0 ? el.maxLength : Infinity;
    if (el.value.length - (end - start) + text.length > max) return;
    el.value = el.value.slice(0, start) + text + el.value.slice(end);
    try { el.setSelectionRange(start + text.length, start + text.length); } catch (e) { /* see above */ }
    el.dispatchEvent(new Event('input', { bubbles: true }));
  }
  function backspace() {
    var el = target, start = null, end = null;
    try { start = el.selectionStart; end = el.selectionEnd; } catch (e) { /* no caret */ }
    if (start === null || start === undefined) { start = end = el.value.length; }
    if (start === end && start > 0) start--;
    if (start === end) return;
    el.value = el.value.slice(0, start) + el.value.slice(end);
    try { el.setSelectionRange(start, start); } catch (e) { /* no caret */ }
    el.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function press(k) {
    if (!target) return;
    switch (k) {
      case '{shift}':
        var now = Date.now();
        if (caps) { caps = false; shift = false; }
        else if (shift && now - lastShift < 400) { caps = true; }
        else { shift = !shift; }
        lastShift = now;
        break;
      case '{bksp}': backspace(); autoShift(); break;
      case '{sym}': layer = 'symbols'; break;
      case '{abc}': layer = 'letters'; break;
      case '{space}': insert(' '); autoShift(); break;
      case '{dotcom}': insert('.com'); break;
      case '{hide}': hide(true); return;
      case '{enter}':
        if (target.tagName === 'TEXTAREA') { insert('\n'); break; }
        var nf = nextField();
        if (nf) { nf.focus(); return; }
        var form = target.form, b = submitButton();
        hide(true);
        if (form && b) { if (form.requestSubmit) form.requestSubmit(b); else b.click(); }
        return;
      default:
        insert(upper() ? k.toUpperCase() : k);
        if (shift && !caps) shift = false;
        autoShift();
    }
    render();
  }

  function show(el) {
    target = el;
    layer = 'letters'; caps = false;
    autoShift();
    render();
    kb.hidden = false;
    document.body.classList.add('osk-open');
    document.body.style.paddingBottom = kb.offsetHeight + 'px';
    keepInView();
  }
  // Scroll so the box being typed into sits above the keyboard.
  function keepInView() {
    if (!target) return;
    var r = target.getBoundingClientRect();
    var bottom = window.innerHeight - kb.offsetHeight - 24;
    if (r.bottom > bottom) window.scrollBy(0, r.bottom - bottom + 40);
    else if (r.top < 90) window.scrollBy(0, r.top - 110);
  }
  function hide(blur) {
    if (blur && target) target.blur();
    target = null;
    kb.hidden = true;
    document.body.classList.remove('osk-open');
    document.body.style.paddingBottom = '';
  }

  // Keep the text box focused while keys are pressed.
  var lastKey = 0;
  kb.addEventListener('pointerdown', function (e) {
    e.preventDefault();
    lastKey = Date.now();
    var b = e.target.closest('.osk-key');
    if (!b) return;
    b.classList.add('down');
    press(b.dataset.k);
    if (b.dataset.k === '{bksp}') {
      repeat = setTimeout(function again() { press('{bksp}'); repeat = setTimeout(again, 80); }, 500);
    }
  });
  ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (ev) {
    kb.addEventListener(ev, function () {
      clearTimeout(repeat);
      Array.prototype.forEach.call(kb.querySelectorAll('.down'), function (b) { b.classList.remove('down'); });
    });
  });
  kb.addEventListener('mousedown', function (e) { e.preventDefault(); });
  // On a touch screen the tap that presses Hide or Enter also sends a click when the finger lifts. If the keyboard has
  // gone by then (or the screen has changed), that click would land on whatever is underneath, so ignore it.
  document.addEventListener('click', function (e) {
    if (Date.now() - lastKey < 500 && !kb.contains(e.target)) { lastKey = 0; e.preventDefault(); e.stopPropagation(); }
  }, true);

  document.addEventListener('focusin', function (e) {
    var el = e.target;
    if (eligible(el)) {
      el.setAttribute('inputmode', 'none'); // stop the system's own keyboard popping up as well
      if (el !== target) show(el); else render();
    } else if (kb.contains(el)) {
      if (target) target.focus(); // a key must never take focus from the text box
    } else {
      hide(false);
    }
  });
  document.addEventListener('focusout', function () {
    setTimeout(function () { if (target && !eligible(document.activeElement)) hide(false); }, 0);
  });
  // A box that already has focus (e.g. autofocus, or after Hide) opens the keyboard when tapped.
  document.addEventListener('click', function (e) {
    if (eligible(e.target) && (kb.hidden || e.target !== target)) { e.target.setAttribute('inputmode', 'none'); show(e.target); }
  });
  if (eligible(document.activeElement)) document.activeElement.setAttribute('inputmode', 'none');
  // Typing on a real keyboard keeps the Shift and Enter labels right.
  document.addEventListener('input', function (e) { if (e.isTrusted && e.target === target) { autoShift(); render(); } });
})();
