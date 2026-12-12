// End-to-end test: kiosk sign-in and sign-out, new visitors, emails, closed/any-time/extra/demo modes, admin pages, reports.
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
    for (const [k, v] of [['mail_from', 'shed@example.com'], ['smtp_host', '127.0.0.1'], ['smtp_port', String(SMTP_PORT)], ['smtp_secure', 'none'], ['reset_seconds', '30'], ['osk', '0'], ['membership_email', 'members@example.com']])
      sql('UPDATE settings SET value = ? WHERE key = ?', [v, k]);
    const today = Number(php('-r', "echo date('N');"));
    sql("UPDATE sessions SET weekday = ?, start_time = '00:00', end_time = '23:59' WHERE name LIKE 'Saturday%'", [today]);
    sql("UPDATE sessions SET weekday = ? WHERE name LIKE 'Wednesday%'", [today % 7 + 1]);
    check(sql('SELECT COUNT(*) n FROM members')[0].n === 10, '10 test people are pre-loaded');
    const starters = sql("SELECT username FROM admins WHERE starter_password = 1 AND must_change_password = 0 ORDER BY id").map((r) => r.username).join(',');
    check(starters === 'chair,secretary,treasurer,shedmanager', 'four starter admins on the shared password: ' + starters);
    const gavinId = sql("SELECT id FROM admins WHERE username = 'gavin'")[0].id;

    browser = await chromium.launch();
    const kiosk = await browser.newPage({ viewport: { width: 1024, height: 768 } });
    const shot = async (name) => { if (SHOTS) await kiosk.screenshot({ path: path.join(SHOTS, name + '.png') }); };
    const kerr = new Set();
    kiosk.on('pageerror', (e) => kerr.add(e.message));
    const home = async (p = kiosk) => p.waitForSelector('#s-home:not([hidden])');
    const choose = async (mode, p = kiosk) => { await p.click(`#s-home [data-mode="${mode}"]`); await p.waitForSelector('#s-login:not([hidden])'); };
    const errorText = async (p = kiosk) => { await p.waitForFunction(() => document.getElementById('login-error').textContent.length > 0); return p.textContent('#login-error'); };
    await kiosk.goto(BASE + '/');
    await home();
    check(await kiosk.isVisible('[data-mode=member]') && await kiosk.isVisible('[data-mode=visitor]') && await kiosk.isVisible('[data-mode=signout]'),
      'start screen has Member, Visitor and Sign out buttons');
    check((await kiosk.textContent('#session-name')).includes('Saturday'), 'start screen names the session that is on');
    await shot('1-start');
    await choose('member');
    check((await kiosk.textContent('#login-title')) === 'Member sign in', 'Member opens the member sign-in form');

    // Unknown person
    await kiosk.fill('#first', 'Nobody'); await kiosk.fill('#pc', '9zz'); await kiosk.click('#f-login button');
    const unknown = await errorText();
    check(unknown.includes("couldn't find") && unknown.includes('Visitor'), 'unknown member gets a helpful message pointing to Visitor');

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
    check((await kiosk.textContent('#hs-title')) === 'Health and safety', 'members see the members\' health and safety statement');
    check((await kiosk.textContent('#contact-box')).includes('Sue Le Page (wife), 07781 000101'), 'the health and safety screen shows their emergency contact to check');
    await kiosk.click('#contact-edit');
    await kiosk.waitForSelector('#s-contact:not([hidden])');
    check((await kiosk.inputValue('#c-name')) === 'Sue Le Page (wife)', 'Change opens their emergency contact, filled in');
    await kiosk.fill('#c-phone', '');
    await kiosk.click('#f-contact button');
    await kiosk.waitForFunction(() => document.getElementById('contact-error').textContent.length > 0);
    check(true, 'an emergency contact needs a phone number');
    await kiosk.fill('#c-phone', '07781 222333');
    await kiosk.click('#f-contact button');
    await kiosk.waitForSelector('#s-hs:not([hidden])');
    check((await kiosk.textContent('#contact-show')).includes('07781 222333'), 'the new emergency contact shows on the health and safety screen');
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
    check(sql("SELECT emergency_phone FROM members WHERE first_name = 'Dave'")[0].emergency_phone === '07781 222333', 'the changed emergency contact is saved');
    const ms = mails.find((m) => m.to[0] === 'members@example.com');
    check(ms && ms.body.includes('Dave Le Page') && ms.body.includes('was: 07781 000101') && ms.body.includes('now: 07781 222333'),
      'the membership secretary is emailed the old and new details');
    check(await kiosk.isVisible('#done-remind') && (await kiosk.textContent('#done-remind')).includes('sign out'), 'the confirmation reminds them to sign out when they leave');

    // Dave again: already signed in
    await kiosk.click('#s-done [data-cancel]');
    await home();
    check(true, 'Done goes back to the start screen');
    await choose('member');
    await kiosk.fill('#first', 'Dave'); await kiosk.fill('#pc', '2AB'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check((await kiosk.textContent('#done-title')).includes('already'), 'signing in twice says "already signed in"');
    check(sql('SELECT COUNT(*) n FROM signins')[0].n === 1, 'only one sign-in stored for Dave');

    // Mike: no email on file, so no email offer
    await kiosk.click('#s-done [data-cancel]');
    await choose('member');
    await kiosk.fill('#first', 'mike'); await kiosk.fill('#pc', 'gy4 6jn'.slice(-3)); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-food:not([hidden])');
    await kiosk.click('.choice.none');
    await kiosk.waitForSelector('#s-hs:not([hidden])');
    check(!(await kiosk.isVisible('#email-block')), 'someone with no email address on file is not offered an email');
    check((await kiosk.textContent('#contact-show')).includes('None recorded'), 'someone with no emergency contact is asked to add one');
    await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check(sql("SELECT food_choice, person_type FROM signins WHERE member_name LIKE 'Mike%'")[0].food_choice === '', 'Mike chose no food');
    check(sql("SELECT person_type FROM signins WHERE member_name LIKE 'Mike%'")[0].person_type === 'member', 'sign-ins record Member or Visitor');

    // A new visitor: first name and full postcode, then their details, then the visitors' health and safety notice.
    await kiosk.click('#s-done [data-cancel]');
    await choose('visitor');
    check((await kiosk.textContent('#pc-label')) === 'Your postcode', 'visitors are asked for their full postcode');
    await kiosk.fill('#first', 'nora'); await kiosk.fill('#pc', '7xy'); await kiosk.click('#f-login button');
    check((await errorText()).includes('full postcode'), 'just the last 3 characters is not enough for a visitor');
    await kiosk.fill('#pc', 'gy77xy'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-vform:not([hidden])');
    check((await kiosk.inputValue('#v-first')) === 'Nora' && (await kiosk.inputValue('#v-postcode')) === 'GY7 7XY', 'a new visitor gets the details form, with name and postcode filled in');
    await kiosk.click('#f-vform button');
    await kiosk.waitForFunction(() => document.getElementById('vform-error').textContent.length > 0);
    check((await kiosk.textContent('#vform-error')).includes('surname, address'), 'surname and address are needed');
    await kiosk.fill('#v-last', 'le page'); await kiosk.fill('#v-address', '1 rue de la lande, castel');
    await kiosk.click('#f-vform button');
    await kiosk.waitForFunction(() => document.getElementById('vform-error').textContent.includes('emergency'));
    check(true, 'visitors must give an emergency contact');
    await kiosk.fill('#v-ename', 'bob le page (husband)'); await kiosk.fill('#v-ephone', 'call him');
    await kiosk.click('#f-vform button');
    await kiosk.waitForFunction(() => document.getElementById('vform-error').textContent.includes('phone'));
    check(true, 'a nonsense emergency phone number is refused');
    await kiosk.fill('#v-ephone', '07781 123456');
    await shot('5-new-visitor');
    await kiosk.click('#f-vform button');
    await kiosk.waitForSelector('#s-food:not([hidden])');
    await kiosk.click('.choice.none');
    await kiosk.waitForSelector('#s-hs:not([hidden])');
    check((await kiosk.textContent('#hs-title')) === 'Health and safety for visitors' && (await kiosk.textContent('#hs-text')).includes('not use any machinery'),
      'visitors see their own health and safety notice');
    check(!(await kiosk.isVisible('#contact-box')), 'visitors are not asked about their emergency contact twice');
    check(!(await kiosk.isVisible('#email-block')), 'no email offered to a visitor who gave no address');
    await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    const nora = sql("SELECT * FROM members WHERE first_name = 'Nora'");
    check(nora.length === 1 && nora[0].last_name === 'Le Page' && nora[0].member_type === 'visitor' && nora[0].postcode === 'GY7 7XY'
      && nora[0].address === '1 Rue de la Lande, Castel' && nora[0].emergency_name === 'Bob Le Page (husband)' && nora[0].emergency_phone === '07781 123456'
      && nora[0].source === 'kiosk', 'the new visitor is stored with address and emergency contact');
    check(sql("SELECT person_type FROM signins WHERE member_name = 'Nora Le Page'")[0].person_type === 'visitor', 'and signed in as a visitor');

    // Signing out
    await kiosk.click('#s-done [data-cancel]');
    await choose('signout');
    check((await kiosk.textContent('#login-go')) === 'Sign out', 'Sign out asks for the same details');
    await kiosk.fill('#first', 'Nora'); await kiosk.fill('#pc', '7XY'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check((await kiosk.textContent('#done-title')).includes('Goodbye, Nora'), 'Nora signs out');
    await shot('6-signed-out');
    check(sql("SELECT signout_time, signout_by FROM signins WHERE member_name = 'Nora Le Page'")[0].signout_by === 'self', 'the sign-out time is stored');
    await kiosk.click('#s-done [data-cancel]');
    await choose('signout');
    await kiosk.fill('#first', 'Nora'); await kiosk.fill('#pc', '7XY'); await kiosk.click('#f-login button');
    check((await errorText()).includes('not signed in'), 'signing out twice says you are not signed in');
    check(!(await kiosk.isVisible('#done-remind')), 'no sign-out reminder after signing out');
    // Nora comes back: her details are shown to confirm, and she adds an email address.
    await kiosk.click('#s-login [data-cancel]');
    await choose('visitor');
    await kiosk.fill('#first', 'Nora'); await kiosk.fill('#pc', 'GY7 7XY'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-vcheck:not([hidden])');
    const vlist = await kiosk.textContent('#vcheck-list');
    check(vlist.includes('1 Rue de la Lande, Castel') && vlist.includes('Bob Le Page (husband), 07781 123456') && vlist.includes('None given'),
      'a returning visitor is shown their details, with their emergency contact, to confirm');
    await shot('6-returning-visitor');
    await kiosk.click('#vcheck-change');
    await kiosk.waitForSelector('#s-vform:not([hidden])');
    check((await kiosk.inputValue('#v-ename')) === 'Bob Le Page (husband)', 'Change my details opens the form filled in');
    await kiosk.fill('#v-email', 'nora@example.com');
    mails.length = 0;
    await kiosk.click('#f-vform button');
    await kiosk.waitForSelector('#s-food:not([hidden])');
    await kiosk.click('.choice.none');
    check(await kiosk.isVisible('#email-block'), 'now she has an email address she is offered a confirmation');
    await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    await new Promise((r) => setTimeout(r, 400));
    check(sql("SELECT email FROM members WHERE first_name = 'Nora'")[0].email === 'nora@example.com', 'the corrected details are saved');
    check(mails.some((m) => m.to[0] === 'members@example.com' && m.body.includes('Nora Le Page (Visitor)') && m.body.includes('now: nora@example.com')),
      'and the membership secretary is told');
    // Alan, a returning visitor who presses Yes
    await kiosk.click('#s-done [data-cancel]');
    await choose('visitor');
    await kiosk.fill('#first', 'Alan'); await kiosk.fill('#pc', 'GY1 1WG'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-vcheck:not([hidden])');
    mails.length = 0;
    await kiosk.click('#vcheck-yes');
    await kiosk.waitForSelector('#s-food:not([hidden])');
    await kiosk.click('.choice.none'); await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    await new Promise((r) => setTimeout(r, 300));
    check(!mails.some((m) => m.to[0] === 'members@example.com'), 'confirming unchanged details sends no email to the membership secretary');
    await kiosk.click('#s-done [data-cancel]');
    await choose('signout');
    await kiosk.fill('#first', 'Alan'); await kiosk.fill('#pc', '1WG'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check((await kiosk.textContent('#done-title')).includes('Goodbye, Alan'), 'visitors sign out with the last 3 characters of their postcode too');
    await kiosk.click('#s-done [data-cancel]');

    // Outside session times: closed if "any time" is switched off, open (no session) if on.
    sql("UPDATE sessions SET start_time = '00:00', end_time = '00:01'");
    sql("UPDATE settings SET value = '0' WHERE key = 'any_time'");
    await kiosk.reload();
    await home();
    check(await kiosk.isVisible('#home-closed') && !(await kiosk.isVisible('#home-open')), 'with "any time" off, sign-in is closed outside the session times');
    check((await kiosk.textContent('#closed-next')).includes('next session'), 'and the screen names the next session');
    check(await kiosk.isVisible('[data-mode=signout]'), 'signing out still works while sign-in is closed');
    await shot('7-closed');
    const r = await kiosk.evaluate(() => fetch('api.php?action=lookup', { method: 'POST', body: JSON.stringify({ first_name: 'Dave', postcode: '2AB' }) }).then((x) => x.json()));
    check(r.error === 'closed', 'the server also refuses sign-ins when closed');
    sql("UPDATE settings SET value = '1' WHERE key = 'any_time'");
    sql("UPDATE settings SET value = '5' WHERE key = 'reset_seconds'");
    await kiosk.reload();
    await home();
    check(await kiosk.isVisible('#home-open'), 'with "any time" on (the default), people can sign in outside the session times');
    await choose('member');
    await kiosk.fill('#first', 'John'); await kiosk.fill('#pc', '8LS'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-hs:not([hidden])');
    check(true, 'no food is offered outside a session');
    await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check(sql("SELECT session_name FROM signins WHERE member_name = 'John Mahy'")[0].session_name === 'Outside session times', 'recorded as "Outside session times"');
    check((await kiosk.textContent('#done-count')).includes('15 seconds'), 'the sign-in confirmation stays up for 15 seconds');
    sql("UPDATE settings SET value = '30' WHERE key = 'reset_seconds'");
    await kiosk.click('#s-done [data-cancel]');

    // Demo mode
    sql("UPDATE settings SET value = '1' WHERE key = 'demo_mode'");
    await kiosk.reload();
    await home();
    check(await kiosk.isVisible('#demo-banner'), 'demo mode opens the screen and shows a banner');
    await choose('member');
    await kiosk.fill('#first', 'Dave'); await kiosk.fill('#pc', '2AB'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-food:not([hidden])');
    await kiosk.click('text=Bacon in bread'); await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    check(sql('SELECT COUNT(*) n FROM signins WHERE demo = 1')[0].n === 1, 'demo sign-ins are stored separately');
    sql("UPDATE settings SET value = '0' WHERE key = 'demo_mode'");
    check(kerr.size === 0, 'no JavaScript errors on the sign-in screen ' + [...kerr].join(' '));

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
    for (const p of ['dashboard', 'here', 'members', 'members&type=visitor', 'member', 'import', 'sessions', 'session&id=2', 'signins', 'reports', 'reports&group=month&from=2026-01-01', 'reports&group=day', 'schedules', 'settings', 'admins']) {
      await admin.goto(BASE + '/admin/?p=' + p);
      const html = await admin.content();
      check(!/(Fatal error|Warning:|Notice:|Deprecated:|Uncaught)/.test(html), 'admin page loads cleanly: ' + p);
    }
    // Add a person, then sign them in at the kiosk later
    await admin.goto(BASE + '/admin/?p=member');
    await admin.fill('input[name=first_name]', 'Gordon'); await admin.fill('input[name=last_name]', 'Le Tissier');
    await admin.fill('input[name=postcode]', 'gy10ab');
    await admin.fill('input[name=emergency_name]', 'Pat Le Tissier (wife)'); await admin.fill('input[name=emergency_phone]', '07781 999888');
    await admin.fill('textarea[name=emergency_note]', 'Asthma: inhaler in his car');
    await admin.click('button.primary');
    const gordon = sql("SELECT * FROM members WHERE first_name = 'Gordon'")[0];
    check(gordon.postcode === 'GY1 0AB' && gordon.member_type === 'member', 'admin can add a person (a member by default, postcode tidied)');
    check(gordon.emergency_name === 'Pat Le Tissier (wife)' && gordon.emergency_phone === '07781 999888' && gordon.emergency_note.includes('inhaler'),
      'admin can record an emergency contact name, phone and note');
    // CSV import
    const csv = path.join(tmp, 'import.csv');
    fs.writeFileSync(csv, 'First Name,Surname,Postcode,Email,Emergency contact,Emergency phone\nRay,Ozanne,GY2 5RT,ray@example.com,Liz Ozanne,07781 555444\nDave,Le Page,GY1 2AB,,,\n,,,,,\n');
    await admin.goto(BASE + '/admin/?p=import');
    await admin.setInputFiles('input[type=file]', csv);
    await admin.click('button.primary');
    const imp = await admin.textContent('main');
    check(imp.includes('Added 1 person') && imp.includes('already on the list'), 'CSV import adds new people and skips existing ones');
    check(sql("SELECT emergency_phone FROM members WHERE first_name = 'Ray'")[0].emergency_phone === '07781 555444', 'CSV import reads emergency contacts');
    // Reports
    await admin.goto(BASE + '/admin/?p=reports&group=week');
    const tiles = await admin.$$eval('.tile b', (b) => b.map((x) => x.textContent));
    check(tiles[0] === '5' && tiles[1] === '5', 'report counts 5 real visits by 5 people (demo excluded, Nora once): ' + tiles.join(','));
    check((await admin.textContent('.tiles')).includes('3 members, 2 visitors'), 'report splits members and visitors');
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
    check(prev.includes('People signed in: 4 (2 members, 2 visitors)') && prev.includes('Dave Le Page') && prev.includes('Nora Le Page (visitor)') && prev.includes('Bacon on toast: 1'),
      'session report preview has numbers, members and visitors, names and food');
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
    // Who's here: who is still signed in, with emergency contacts behind a button
    await admin.goto(BASE + '/admin/?p=here');
    const hereNames = await admin.$$eval('table.here tbody tr:not(.ec) td:first-child', (t) => t.map((x) => x.textContent.trim()));
    check(hereNames.join('|') === 'Dave Le Page|John Mahy|Mike Robin|Nora Le Page', "Who's here lists everyone not signed out (demo and signed-out people excluded): " + hereNames.join(', '));
    check((await admin.textContent('.here-count')).includes('3 members, 1 visitor'), "Who's here counts members and visitors");
    const ecRow = await admin.$('tr.ec:has-text("Diabetic")');
    check(ecRow && !(await ecRow.isVisible()), 'emergency details are hidden at first');
    await admin.click('tr:has-text("John Mahy") [data-reveal]');
    check(await ecRow.isVisible() && (await ecRow.textContent()).includes('Ann Mahy') && (await ecRow.textContent()).includes('07781 000103'),
      'the Emergency contact button reveals name, phone and note');
    check((await admin.textContent('tr:has-text("Mike Robin") + tr.ec')).includes('No emergency contact'), 'people without an emergency contact are flagged');
    await admin.click('#show-all-contacts');
    check((await admin.$$eval('tr.ec', (r) => r.filter((x) => !x.hidden).length)) === 4, 'one button shows every emergency contact');
    if (SHOTS) await admin.screenshot({ path: path.join(SHOTS, '10-whos-here.png'), fullPage: true });
    await admin.click('tr:has-text("Mike Robin") button:has-text("Sign out")');
    check(!(await admin.textContent('table.here')).includes('Mike Robin') && (await admin.textContent('main')).includes('Signed out today'), 'an admin can sign someone out');
    check(sql("SELECT signout_by FROM signins WHERE member_name = 'Mike Robin'")[0].signout_by === 'gavin', 'and it records who did');

    // Extra session, started and ended by an admin
    await admin.fill('input[name=name]', 'Evening workshop');
    await admin.click('button:has-text("Start an extra session")');
    check((await admin.textContent('main')).includes('has started'), 'an admin can start an extra session');
    await kiosk.reload();
    await home();
    check((await kiosk.textContent('#session-name')).includes('Evening workshop'), 'the screen shows the extra session');
    await choose('member');
    await kiosk.fill('#first', 'Peter'); await kiosk.fill('#pc', '4DX'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-hs:not([hidden])');
    await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    const pete = sql("SELECT session_name, extra_session_id FROM signins WHERE member_name = 'Peter Brehaut'")[0];
    check(pete.session_name === 'Evening workshop' && pete.extra_session_id === 1, 'sign-ins during it are recorded against the extra session');
    await admin.goto(BASE + '/admin/?p=here');
    await admin.click('button:has-text("End this session")');
    check(sql("SELECT ended_by FROM extra_sessions")[0].ended_by === 'gavin', 'an admin can end the extra session');
    check((await admin.textContent('table.here')).includes('Peter Brehaut'), 'people stay on the Who\'s here list until they sign out');
    admin.once('dialog', (d) => d.accept());
    await admin.click('button:has-text("Sign everyone out")');
    check(sql("SELECT COUNT(*) n FROM signins WHERE signout_time = '' AND demo = 0")[0].n === 0, '"Sign everyone out" clears the list at the end of the day');

    // Committee members in the building: an admin linked to their People record, with a photo
    const steveId = sql("SELECT id FROM members WHERE first_name = 'Steve'")[0].id;
    const pic = path.join(tmp, 'face.png');
    await admin.screenshot({ path: pic, clip: { x: 0, y: 0, width: 300, height: 200 } });
    await admin.goto(BASE + '/admin/?p=admins');
    const card = admin.locator('form.committee-card:has(h3:text-is("gavin"))');
    await card.locator('select[name=member_id]').selectOption(String(steveId));
    await card.locator('input[type=file]').setInputFiles(pic);
    await admin.waitForFunction(() => [...document.querySelectorAll('input[name=photo_data]')].some((i) => i.value.startsWith('data:image/jpeg')));
    check(await card.locator('[data-face] img').count() === 1, 'a chosen photo is shown straight away on the Admins page');
    await card.locator('button:has-text("Save")').click();
    const g = sql("SELECT member_id, on_screen, length(photo) n, photo_at FROM admins WHERE username = 'gavin'")[0];
    check(g.member_id === steveId && g.on_screen === 1 && g.n > 1000, 'an admin can be linked to their People record and given a photo');
    const photoRes = await admin.request.get(BASE + '/api.php?action=photo&id=' + gavinId);
    const dims = php('-r', 'echo json_encode(getimagesizefromstring(base64_decode($argv[1])));', (await photoRes.body()).toString('base64'));
    check(photoRes.headers()['content-type'] === 'image/jpeg' && JSON.parse(dims)[0] === 200 && JSON.parse(dims)[1] === 200,
      'the photo is cropped to a square JPEG: ' + dims);
    await kiosk.reload();
    await home();
    check(await kiosk.isHidden('#committee'), 'no committee bar while no committee member is signed in');
    await choose('member');
    check(await kiosk.isHidden('#committee'), 'the bar is not shown on the sign-in form');
    await kiosk.fill('#first', 'Steve'); await kiosk.fill('#pc', '9QE'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-food:not([hidden]), #s-hs:not([hidden])');
    if (await kiosk.isVisible('#s-food')) await kiosk.click('text=No food');
    await kiosk.waitForSelector('#s-hs:not([hidden])');
    await kiosk.click('#agree'); await kiosk.click('#confirm');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    await kiosk.waitForSelector('#committee:not([hidden])');
    check((await kiosk.textContent('#committee')).includes('Steve'), 'once a committee member signs in, their first name is in the bar');
    await kiosk.waitForFunction(() => { const i = document.querySelector('#committee img'); return i && i.complete && i.naturalWidth > 0; });
    check(true, 'and their photo shows');
    await shot('5-committee');
    await kiosk.click('#s-done [data-cancel]');
    await home();
    check(await kiosk.isVisible('#committee'), 'the bar stays on the start screen');
    sql("UPDATE admins SET on_screen = 0 WHERE username = 'gavin'");
    check(JSON.parse(await (await admin.request.get(BASE + '/api.php?action=status')).text()).committee.length === 0
      && (await admin.request.get(BASE + '/api.php?action=photo&id=' + gavinId)).status() === 404,
      'an admin can be left off the screen (and their photo is not served)');
    sql("UPDATE admins SET on_screen = 1 WHERE username = 'gavin'");
    await choose('signout');
    await kiosk.fill('#first', 'Steve'); await kiosk.fill('#pc', '9QE'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    await kiosk.waitForSelector('#committee', { state: 'hidden' });
    check(true, 'when they sign out they leave the bar');
    await admin.goto(BASE + '/admin/?p=admins');
    await card.locator('input[name=remove_photo]').check();
    await card.locator('button:has-text("Save")').click();
    check(sql("SELECT photo IS NULL p FROM admins WHERE username = 'gavin'")[0].p === 1, 'a photo can be removed');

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
    await home(tp);
    check(!(await tp.isVisible('.osk')), 'keyboard is hidden on the start screen');
    await tp.tap('[data-mode=member]');
    await tp.waitForSelector('#s-login:not([hidden])');
    check(await tp.isVisible('.osk'), 'choosing Member shows the on-screen keyboard, ready for the name');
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
    await tp.waitForTimeout(600);
    await tp.tap('.choice.none');
    await tp.tap('#s-hs [data-cancel]');
    // A new visitor's emergency phone box gets a number pad.
    await home(tp);
    await tp.tap('[data-mode=visitor]');
    await tp.waitForSelector('#s-login:not([hidden])');
    await typeKeys('zed'); await tap('{enter}'); await typeKeys('gy11aa'); await tap('{enter}');
    await tp.waitForSelector('#s-vform:not([hidden])');
    check(await tp.evaluate(() => document.activeElement.id) === 'v-last' && await tp.isVisible('.osk'), 'new visitor form opens with the keyboard on the surname box');
    await tp.tap('#v-ephone');
    check(await tp.isVisible('.osk-key[data-k="+"]') && !(await tp.isVisible('.osk-key[data-k="q"]')), 'the phone number box gets a number pad');
    await typeKeys('07781'); await tap('{space}'); await typeKeys('1');
    check((await tp.inputValue('#v-ephone')) === '07781 1', 'typing a phone number on it: ' + await tp.inputValue('#v-ephone'));
    await tap('{hide}');
    check(!(await tp.isVisible('.osk')), 'Hide puts the keyboard away');
    check(await tp.isVisible('#s-vform'), 'tapping Hide does not also press the button underneath it');
    await tp.tap('#s-vform [data-cancel]');
    // Admin via the lobby button gets the keyboard; admin elsewhere doesn't.
    await tp.goto(BASE + '/admin/?from=kiosk');
    await tp.tap('input[name=username]');
    check(await tp.isVisible('.osk'), 'admin login from the lobby has the on-screen keyboard');
    check(!(await admin.$('.osk')), 'admin pages on other devices have no on-screen keyboard');
    await tp.fill('input[name=username]', 'gavin'); await tp.fill('input[name=password]', process.env.ADMIN_PASSWORD);
    await tp.click('button.primary');
    await tp.goto(BASE + '/admin/?p=member');
    await tp.tap('input[name=email]');
    check(await tp.isVisible('.osk-key[data-k="@"]') && await tp.isVisible('.osk-key[data-k="{dotcom}"]'), 'email boxes get @ and .com keys');
    await typeKeys('mike'); await tap('@'); await typeKeys('shed'); await tap('{dotcom}');
    check((await tp.inputValue('input[name=email]')) === 'mike@shed.com', 'email typed on the keyboard: ' + await tp.inputValue('input[name=email]'));
    await tap('{sym}');
    check(await tp.isVisible('.osk-key[data-k="£"]'), '?123 shows numbers and symbols');
    await tap('{hide}');
    // Switch it off in Settings
    sql("UPDATE settings SET value = '0' WHERE key = 'osk'");
    await tp.goto(BASE + '/');
    await home(tp);
    await tp.tap('[data-mode=member]');
    await tp.waitForSelector('#s-login:not([hidden])');
    await tp.tap('#first');
    check(!(await tp.isVisible('.osk')), 'the on-screen keyboard can be switched off in Settings');
    await touchCtx.close();

    const lobby = await browser.newPage({ viewport: { width: 1024, height: 768 } });
    await lobby.clock.install();
    await lobby.goto(BASE + '/');
    await home(lobby);
    check(await lobby.isVisible('a.admin-link'), 'sign-in screen has an Admin button');
    if (SHOTS) await lobby.screenshot({ path: path.join(SHOTS, '8-admin-button.png') });
    await lobby.click('a.admin-link');
    await lobby.waitForSelector('input[name=password]');
    check(await lobby.isVisible('a.back'), 'admin login from the lobby has a way back');
    await lobby.clock.runFor(61000);
    await lobby.waitForSelector('#s-home:not([hidden])', { timeout: 10000 });
    check(true, 'untouched admin login page goes back to the sign-in screen');
    await lobby.click('a.admin-link');
    await lobby.fill('input[name=username]', 'gavin'); await lobby.fill('input[name=password]', process.env.ADMIN_PASSWORD);
    await lobby.click('button.primary');
    check((await lobby.textContent('#logout button')).includes('return to sign-in screen'), 'signed-in admin from the lobby sees "Sign out and return"');
    await lobby.click('#logout button');
    await home(lobby);
    check(true, 'signing out returns to the sign-in screen');
    await lobby.goto(BASE + '/admin/?from=kiosk&p=members');
    check((await lobby.textContent('h1')) === 'Admin sign-in', 'and the admin really is signed out');
    await lobby.fill('input[name=username]', 'gavin'); await lobby.fill('input[name=password]', process.env.ADMIN_PASSWORD);
    await lobby.click('button.primary');
    await lobby.waitForSelector('#logout');
    await lobby.clock.runFor(106000);
    check(await lobby.isVisible('#kiosk-note'), 'a warning shows before an unattended admin page closes');
    await lobby.clock.runFor(16000);
    await lobby.waitForSelector('#s-home:not([hidden])', { timeout: 10000 });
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
