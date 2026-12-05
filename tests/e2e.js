// End-to-end test: kiosk sign-in, emails, closed/demo modes, admin pages, reports.
// Run:  node tests/e2e.js   (needs PHP 8.1+ with pdo_sqlite, and Playwright with Chromium)
const { chromium } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const net = require('net');
const fs = require('fs');
const os = require('os');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
const PORT = 8096, SMTP_PORT = 2526;
const BASE = `http://127.0.0.1:${PORT}`;
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'shed-test-'));
const SHOTS = process.env.SHOTS || '';
const env = { ...process.env, SHED_DB_PATH: path.join(tmp, 'test.sqlite') };
let failures = 0, passes = 0;
const check = (ok, what) => { if (ok) passes++; else failures++; console.log((ok ? 'PASS ' : 'FAIL ') + what); };
const sql = (q, p = []) => JSON.parse(execFileSync('php', [path.join(ROOT, 'tests/sql.php'), q, JSON.stringify(p)], { env }).toString());
const php = (...args) => execFileSync('php', args, { env }).toString();

// A tiny pretend mail server that keeps what it receives.
const mails = [];
const smtp = net.createServer((sock) => {
  let data = false, buf = '', cur = { to: [], body: '' };
  sock.write('220 test\r\n');
  sock.on('data', (chunk) => {
    buf += chunk.toString();
    let i;
    while ((i = buf.indexOf('\r\n')) >= 0) {
      const line = buf.slice(0, i); buf = buf.slice(i + 2);
      if (data) {
        if (line === '.') { data = false; mails.push(cur); cur = { to: [], body: '' }; sock.write('250 ok\r\n'); }
        else cur.body += line + '\n';
        continue;
      }
      const c = line.slice(0, 4).toUpperCase();
      if (c === 'EHLO') sock.write('250-test\r\n250 OK\r\n');
      else if (c === 'RCPT') { cur.to.push(line.match(/<(.*)>/)[1]); sock.write('250 ok\r\n'); }
      else if (c === 'DATA') { data = true; sock.write('354 go\r\n'); }
      else if (c === 'QUIT') { sock.end('221 bye\r\n'); }
      else sock.write('250 ok\r\n');
    }
  });
});

(async () => {
  await new Promise((r) => smtp.listen(SMTP_PORT, '127.0.0.1', r));
  const server = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', path.join(ROOT, 'public')], { env, stdio: 'ignore' });
  let serverGone = false;
  server.on('exit', () => { serverGone = true; });
  await new Promise((r) => setTimeout(r, 800));
  if (serverGone) { console.log(`FAIL port ${PORT} is already in use (an old test server?)`); smtp.close(); process.exit(1); }
  let browser;
  try {
    // Set up: an admin, email through the pretend server, the food session open all of today.
    sql('SELECT 1');
    php(path.join(ROOT, 'tools/create_admin.php'), 'gavin', 'gavin@example.com');
    sql("UPDATE settings SET value = ? WHERE key = 'mail_mode'", ['smtp']);
    for (const [k, v] of [['mail_from', 'shed@example.com'], ['smtp_host', '127.0.0.1'], ['smtp_port', String(SMTP_PORT)], ['smtp_secure', 'none'], ['reset_seconds', '30'], ['osk', '0']])
      sql('UPDATE settings SET value = ? WHERE key = ?', [v, k]);
    const today = Number(php('-r', "echo date('N');"));
    sql("UPDATE sessions SET weekday = ?, start_time = '00:00', end_time = '23:59' WHERE name LIKE 'Saturday%'", [today]);
    sql("UPDATE sessions SET weekday = ? WHERE name LIKE 'Wednesday%'", [today % 7 + 1]);
    check(sql('SELECT COUNT(*) n FROM members')[0].n === 10, '10 test visitors are pre-loaded');
    const starters = sql("SELECT username FROM admins WHERE starter_password = 1 AND must_change_password = 0 ORDER BY id").map((r) => r.username).join(',');
    check(starters === 'chair,secretary,treasurer,shedmanager', 'four starter admins on the shared password: ' + starters);
    const gavinId = sql("SELECT id FROM admins WHERE username = 'gavin'")[0].id;

    browser = await chromium.launch();
    const kiosk = await browser.newPage({ viewport: { width: 1024, height: 768 } });
    const shot = async (name) => { if (SHOTS) await kiosk.screenshot({ path: path.join(SHOTS, name + '.png') }); };
    await kiosk.goto(BASE + '/');
    await kiosk.waitForSelector('#s-login:not([hidden])');
    check(await kiosk.isVisible('#s-login'), 'kiosk shows the sign-in form while a session is open');
    await shot('1-sign-in');

    // Unknown person
    await kiosk.fill('#first', 'Nobody'); await kiosk.fill('#pc', '9zz'); await kiosk.click('#f-login button');
    await kiosk.waitForFunction(() => document.getElementById('login-error').textContent.length > 0);
    check((await kiosk.textContent('#login-error')).includes("couldn't find"), 'unknown person gets a helpful message');

    // Dave: food, health and safety, email
    await kiosk.fill('#first', ' dave '); await kiosk.fill('#pc', '2ab'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-food:not([hidden])', { timeout: 5000 }).catch(async (e) => {
      throw new Error('food screen did not appear; message on screen: ' + (await kiosk.textContent('#login-error')) + ' screen=' + (await kiosk.evaluate(() => [...document.querySelectorAll('.screen')].filter(s => !s.hidden).map(s => s.id + ':' + getComputedStyle(s).display).join())) + ' food=' + (await kiosk.innerHTML('#food-choices')).slice(0,200));
    });
    const choices = await kiosk.$$eval('.choice', (b) => b.map((x) => x.textContent));
    check(choices.join('|') === 'Bacon on toast|Bacon in bread|No food for me today, thanks', 'food choices come from the session: ' + choices.join(', '));
    await shot('2-food');
    await kiosk.click('text=Bacon on toast');
    await kiosk.waitForSelector('#s-hs:not([hidden])');
    check((await kiosk.textContent('#email-label')).includes('d••'), 'email offer shows a masked address');
    await kiosk.click('#want-email');
    await shot('3-health-and-safety');
    await kiosk.click('#confirm');
    check((await kiosk.textContent('#hs-error')).includes('tick'), 'cannot sign in without agreeing');
    await kiosk.click('#agree');
    await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    const done = await kiosk.textContent('#s-done');
    check(done.includes('Dave') && done.includes('bacon on toast') && done.includes('emailed'), 'Dave is signed in with food and an email');
    await shot('4-done');
    await new Promise((r) => setTimeout(r, 400));
    check(mails.some((m) => m.to[0] === 'dave.lepage@example.com' && m.body.includes('Bacon on toast') && m.body.includes('health and safety')), 'confirmation email reached Dave');

    // Dave again: already signed in
    await kiosk.click('#s-done [data-cancel]');
    await kiosk.fill('#first', 'Dave'); await kiosk.fill('#pc', '2AB'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check((await kiosk.textContent('#done-title')).includes('already'), 'signing in twice says "already signed in"');
    check(sql('SELECT COUNT(*) n FROM signins')[0].n === 1, 'only one sign-in stored for Dave');

    // Mike: no email on file, no food, types an address
    await kiosk.click('#s-done [data-cancel]');
    await kiosk.fill('#first', 'mike'); await kiosk.fill('#pc', 'gy4 6jn'.slice(-3)); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-food:not([hidden])');
    await kiosk.click('.choice.none');
    await kiosk.click('#want-email');
    check(await kiosk.isVisible('#email-address'), 'someone with no email on file can type one');
    await kiosk.fill('#email-address', 'mike@example.com');
    await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    await new Promise((r) => setTimeout(r, 400));
    check(mails.some((m) => m.to[0] === 'mike@example.com'), 'confirmation sent to the typed address');
    check(sql("SELECT food_choice FROM signins WHERE member_name LIKE 'Mike%'")[0].food_choice === '', 'Mike chose no food');

    // Closed outside the session window
    sql("UPDATE sessions SET start_time = '00:00', end_time = '00:01'");
    await kiosk.reload();
    await kiosk.waitForSelector('#s-closed:not([hidden])');
    check((await kiosk.textContent('#closed-next')).includes('next session'), 'kiosk is closed outside the window and names the next session');
    await shot('5-closed');
    const r = await kiosk.evaluate(() => fetch('api.php?action=lookup', { method: 'POST', body: JSON.stringify({ first_name: 'Dave', postcode: '2AB' }) }).then((x) => x.json()));
    check(r.error === 'closed', 'the server also refuses sign-ins when closed');

    // Demo mode
    sql("UPDATE settings SET value = '1' WHERE key = 'demo_mode'");
    await kiosk.reload();
    await kiosk.waitForSelector('#s-login:not([hidden])');
    check(await kiosk.isVisible('#demo-banner'), 'demo mode opens the screen and shows a banner');
    await kiosk.fill('#first', 'Dave'); await kiosk.fill('#pc', '2AB'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-food:not([hidden])');
    await kiosk.click('text=Bacon in bread'); await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check(sql('SELECT COUNT(*) n FROM signins WHERE demo = 1')[0].n === 1, 'demo sign-ins are stored separately');
    sql("UPDATE settings SET value = '0' WHERE key = 'demo_mode'");

    // Admin
    const admin = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errs = [];
    admin.on('pageerror', (e) => errs.push(e.message));
    await admin.goto(BASE + '/admin/');
    await admin.fill('input[name=username]', 'gavin'); await admin.fill('input[name=password]', 'wrong-password');
    await admin.click('button.primary');
    check((await admin.textContent('body')).includes('Wrong username or password'), 'wrong admin password is refused');
    await admin.fill('input[name=username]', 'gavin'); await admin.fill('input[name=password]', process.env.ADMIN_PASSWORD);
    await admin.click('button.primary');
    check((await admin.textContent('h1')).startsWith('Today'), 'admin can sign in');
    for (const p of ['dashboard', 'members', 'member', 'import', 'sessions', 'session&id=2', 'signins', 'reports', 'reports&group=month&from=2026-01-01', 'reports&group=day', 'schedules', 'settings', 'admins']) {
      await admin.goto(BASE + '/admin/?p=' + p);
      const html = await admin.content();
      check(!/(Fatal error|Warning:|Notice:|Deprecated:|Uncaught)/.test(html), 'admin page loads cleanly: ' + p);
    }
    // Add a person, then sign them in at the kiosk later
    await admin.goto(BASE + '/admin/?p=member');
    await admin.fill('input[name=first_name]', 'Gordon'); await admin.fill('input[name=last_name]', 'Le Tissier');
    await admin.fill('input[name=postcode]', 'gy10ab');
    await admin.click('button.primary');
    check(sql("SELECT postcode FROM members WHERE first_name = 'Gordon'")[0].postcode === 'GY1 0AB', 'admin can add a person (postcode tidied)');
    // CSV import
    const csv = path.join(tmp, 'import.csv');
    fs.writeFileSync(csv, 'First Name,Surname,Postcode,Email\nRay,Ozanne,GY2 5RT,ray@example.com\nDave,Le Page,GY1 2AB,\n,,,\n');
    await admin.goto(BASE + '/admin/?p=import');
    await admin.setInputFiles('input[type=file]', csv);
    await admin.click('button.primary');
    const imp = await admin.textContent('main');
    check(imp.includes('Added 1 person') && imp.includes('already on the list'), 'CSV import adds new people and skips existing ones');
    // Reports
    await admin.goto(BASE + '/admin/?p=reports&group=week');
    const tiles = await admin.$$eval('.tile b', (b) => b.map((x) => x.textContent));
    check(tiles[0] === '2' && tiles[1] === '2', 'report counts 2 real visits by 2 people (demo excluded): ' + tiles.join(','));
    if (SHOTS) await admin.screenshot({ path: path.join(SHOTS, '6-reports.png'), fullPage: true });
    const csvResp = await admin.request.get(BASE + '/admin/?p=reports&group=month&csv=1');
    check((await csvResp.text()).includes('Visits'), 'report downloads as CSV');

    // After-session report: give the session a recipient, then let the session close.
    await admin.goto(BASE + '/admin/?p=session&id=2');
    await admin.check(`input[name="admins[]"][value="${gavinId}"]`);
    await admin.fill('input[name=extra]', 'chair@example.com, not-an-email');
    await admin.click('button.primary:has-text("Save session")');
    check(sql('SELECT report_admin_ids, report_extra_emails FROM sessions WHERE id = 2')[0].report_extra_emails === 'chair@example.com', 'session report recipients saved (bad address dropped)');
    await admin.click('button:has-text("Preview the last report")');
    const prev = await admin.textContent('pre.preview');
    check(prev.includes('People signed in: 2') && prev.includes('Dave Le Page') && prev.includes('Bacon on toast: 1'), 'session report preview has numbers, names and food');
    // Weekly report due now
    sql("UPDATE scheduled_reports SET send_day = ?, send_time = '00:00', report_admin_ids = ? WHERE frequency = 'weekly'", [today, String(gavinId)]);
    mails.length = 0;
    await admin.goto(BASE + '/admin/?p=schedules');
    await admin.click('button:has-text("Check and send anything due now")');
    await new Promise((r) => setTimeout(r, 400));
    const sessionMails = mails.filter((m) => m.body.includes('session report'));
    check(sessionMails.length === 2 && sessionMails.some((m) => m.to[0] === 'gavin@example.com') && sessionMails.some((m) => m.to[0] === 'chair@example.com'),
      'after the session closes its report goes to the chosen admins and addresses');
    check(mails.some((m) => m.body.includes('Weekly footfall') && m.to[0] === 'gavin@example.com'), 'weekly scheduled report sent on its day');
    const n = mails.length;
    await admin.click('button:has-text("Check and send anything due now")');
    await new Promise((r) => setTimeout(r, 300));
    check(mails.length === n, 'reports are only sent once per session or period');
    check((await admin.textContent('main')).includes('Recently sent'), 'report log is shown');
    // Web timer address
    const key = sql("SELECT value FROM settings WHERE key = 'cron_key'")[0].value;
    check((await (await admin.request.get(BASE + '/cron.php?key=nope')).status()) === 403, 'timer address needs the secret key');
    check((await (await admin.request.get(BASE + '/cron.php?key=' + key)).text()).includes('Nothing due'), 'timer address works with the key');
    if (SHOTS) { await admin.goto(BASE + '/admin/?p=schedules'); await admin.screenshot({ path: path.join(SHOTS, '7-email-reports.png'), fullPage: true }); }
    check(errs.length === 0, 'no JavaScript errors in admin pages ' + errs.join(' '));
    // Admin button on the lobby screen (demo mode so the screen is open)
    sql("UPDATE settings SET value = '1' WHERE key = 'demo_mode'");
    // On-screen keyboard, used by tapping as on the touch screen (the tests above type on a real keyboard)
    sql("UPDATE settings SET value = '1' WHERE key = 'osk'");
    const touchCtx = await browser.newContext({ viewport: { width: 1280, height: 800 }, hasTouch: true });
    const tp = await touchCtx.newPage();
    const tap = async (k) => tp.tap(`.osk-key[data-k="${k}"]`);
    const typeKeys = async (text) => { for (const ch of text) await tap(ch === ' ' ? '{space}' : ch.toLowerCase()); };
    await tp.goto(BASE + '/');
    await tp.waitForSelector('#s-login:not([hidden])');
    check(!(await tp.isVisible('.osk')), 'keyboard is hidden until a box is tapped');
    await tp.tap('#first');
    check(await tp.isVisible('.osk'), 'tapping a text box shows the on-screen keyboard');
    check((await tp.getAttribute('#first', 'inputmode')) === 'none', "Windows' own keyboard is told to stay away");
    await typeKeys('davx'); await tap('{bksp}'); await typeKeys('e');
    check((await tp.inputValue('#first')) === 'Dave', 'typing on it works, with a capital first letter and backspace: ' + await tp.inputValue('#first'));
    check((await tp.textContent('.osk-enter')).includes('Next'), 'Enter key says Next on the first box');
    await tap('{enter}');
    check(await tp.evaluate(() => document.activeElement.id) === 'pc', 'Next moves to the postcode box');
    await typeKeys('2ab');
    check((await tp.inputValue('#pc')) === '2AB', 'postcode comes out in capitals');
    check((await tp.textContent('.osk-enter')).includes('Sign in'), 'Enter key on the last box says Sign in');
    if (SHOTS) await tp.screenshot({ path: path.join(SHOTS, '9-keyboard.png') });
    await tap('{enter}');
    await tp.waitForSelector('#s-food:not([hidden])');
    check(!(await tp.isVisible('.osk')), 'keyboard goes away after signing in');
    await tp.tap('.choice.none');
    await tp.tap('#want-email');
    await tp.evaluate(() => { window.__p = true; });
    // Dave has an email on file, so try someone without: start again as Mike.
    await tp.tap('#s-hs [data-cancel]');
    await tp.tap('#first'); await typeKeys('mike'); await tap('{enter}'); await typeKeys('6jn'); await tap('{enter}');
    await tp.waitForSelector('#s-food:not([hidden])');
    await tp.tap('.choice.none');
    await tp.tap('#want-email');
    await tp.waitForSelector('#email-address:visible');
    await tp.tap('#email-address');
    check(await tp.isVisible('.osk-key[data-k="@"]') && await tp.isVisible('.osk-key[data-k="{dotcom}"]'), 'email boxes get @ and .com keys');
    await typeKeys('mike'); await tap('@'); await typeKeys('shed'); await tap('{dotcom}');
    check((await tp.inputValue('#email-address')) === 'mike@shed.com', 'email typed on the keyboard: ' + await tp.inputValue('#email-address'));
    await tap('{sym}');
    check(await tp.isVisible('.osk-key[data-k="£"]'), '?123 shows numbers and symbols');
    await tap('{hide}');
    check(!(await tp.isVisible('.osk')), 'Hide puts the keyboard away');
    // Admin via the lobby button gets the keyboard; admin elsewhere doesn't.
    await tp.goto(BASE + '/admin/?from=kiosk');
    await tp.tap('input[name=username]');
    check(await tp.isVisible('.osk'), 'admin login from the lobby has the on-screen keyboard');
    check(!(await admin.$('.osk')), 'admin pages on other devices have no on-screen keyboard');
    // Switch it off in Settings
    sql("UPDATE settings SET value = '0' WHERE key = 'osk'");
    await tp.goto(BASE + '/');
    await tp.waitForSelector('#s-login:not([hidden])');
    await tp.tap('#first');
    check(!(await tp.isVisible('.osk')), 'the on-screen keyboard can be switched off in Settings');
    await touchCtx.close();

    const lobby = await browser.newPage({ viewport: { width: 1024, height: 768 } });
    await lobby.clock.install();
    await lobby.goto(BASE + '/');
    await lobby.waitForSelector('#s-login:not([hidden])');
    check(await lobby.isVisible('a.admin-link'), 'sign-in screen has an Admin button');
    if (SHOTS) await lobby.screenshot({ path: path.join(SHOTS, '8-admin-button.png') });
    await lobby.click('a.admin-link');
    await lobby.waitForSelector('input[name=password]');
    check(await lobby.isVisible('a.back'), 'admin login from the lobby has a way back');
    await lobby.clock.runFor(61000);
    await lobby.waitForSelector('#s-login:not([hidden])', { timeout: 10000 });
    check(true, 'untouched admin login page goes back to the sign-in screen');
    await lobby.click('a.admin-link');
    await lobby.fill('input[name=username]', 'gavin'); await lobby.fill('input[name=password]', process.env.ADMIN_PASSWORD);
    await lobby.click('button.primary');
    check((await lobby.textContent('#logout button')).includes('return to sign-in screen'), 'signed-in admin from the lobby sees "Sign out and return"');
    await lobby.click('#logout button');
    await lobby.waitForSelector('#s-login:not([hidden])');
    check(true, 'signing out returns to the sign-in screen');
    await lobby.goto(BASE + '/admin/?from=kiosk&p=members');
    check((await lobby.textContent('h1')) === 'Admin sign-in', 'and the admin really is signed out');
    await lobby.fill('input[name=username]', 'gavin'); await lobby.fill('input[name=password]', process.env.ADMIN_PASSWORD);
    await lobby.click('button.primary');
    await lobby.waitForSelector('#logout');
    await lobby.clock.runFor(106000);
    check(await lobby.isVisible('#kiosk-note'), 'a warning shows before an unattended admin page closes');
    await lobby.clock.runFor(16000);
    await lobby.waitForSelector('#s-login:not([hidden])', { timeout: 10000 });
    await lobby.goto(BASE + '/admin/?p=members');
    check((await lobby.textContent('h1')) === 'Admin sign-in', 'an unattended admin page signs out and returns to the sign-in screen');
    sql("UPDATE settings SET value = '0' WHERE key = 'demo_mode'");
    const plain = await admin.$('#logout button');
    check((await plain.textContent()).trim() === 'Sign out' && !(await admin.$('body[data-kiosk-idle]')), 'admins elsewhere keep the normal sign-out and no auto-return');

    // Starter account signs in with the simple shared password, and the Admins page reminds to change it
    const st = await browser.newPage();
    await st.goto(BASE + '/admin/');
    await st.fill('input[name=username]', 'treasurer'); await st.fill('input[name=password]', 'shed2026');
    await st.click('button.primary');
    check((await st.textContent('h1')).startsWith('Today'), 'starter account signs in with shed2026 and goes straight in');
    await st.goto(BASE + '/admin/?p=admins');
    check((await st.textContent('main')).includes('Still on the shared starter password'), 'Admins page reminds which accounts use the shared password');
    await st.close();

    // An admin marked "must change password" must choose a new one before anything else
    php(path.join(ROOT, 'tools/create_admin.php'), 'newbie');
    sql("UPDATE admins SET must_change_password = 1 WHERE username = 'newbie'");
    const nb = await browser.newPage();
    await nb.goto(BASE + '/admin/');
    await nb.fill('input[name=username]', 'newbie'); await nb.fill('input[name=password]', process.env.ADMIN_PASSWORD);
    await nb.click('button.primary');
    await nb.goto(BASE + '/admin/?p=reports');
    check((await nb.textContent('main')).includes('Choose your own password'), 'starter password: other pages are blocked until it is changed');
    await nb.fill('input[name=current]', process.env.ADMIN_PASSWORD);
    await nb.fill('input[name=new]', process.env.ADMIN_PASSWORD); await nb.fill('input[name=new2]', process.env.ADMIN_PASSWORD);
    await nb.click('.must-change button');
    check((await nb.textContent('main')).includes('different from the one you were given'), 'the starter password cannot be kept');
    await nb.fill('input[name=current]', process.env.ADMIN_PASSWORD);
    await nb.fill('input[name=new]', 'a-brand-new-password'); await nb.fill('input[name=new2]', 'a-brand-new-password');
    await nb.click('.must-change button');
    await nb.goto(BASE + '/admin/?p=reports');
    check((await nb.textContent('h1')) === 'Footfall reports', 'after choosing a new password everything opens');
    check(sql("SELECT must_change_password m FROM admins WHERE username = 'newbie'")[0].m === 0, 'the marker is cleared');
    await nb.close();

    // Security basics
    const lib = await admin.request.get(BASE + '/../lib/db.php');
    check(lib.status() === 404 || !(await lib.text()).includes('<?php'), 'code and database are outside the public folder');
    const anon = await browser.newPage();
    await anon.goto(BASE + '/admin/?p=members');
    check((await anon.textContent('h1')) === 'Admin sign-in', 'admin pages need a login');
  } catch (e) {
    failures++; console.log('FAIL (crash) ' + e.stack);
  } finally {
    if (browser) await browser.close();
    server.kill(); smtp.close();
    fs.rmSync(tmp, { recursive: true, force: true });
    console.log(`\n${passes} passed, ${failures} failed`);
    process.exit(failures ? 1 : 0);
  }
})();
