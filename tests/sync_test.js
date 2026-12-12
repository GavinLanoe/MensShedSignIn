// Backup copy test: a main copy (the Shed PC) and a backup copy (e.g. a web server at home) side by side.
// Run:  node tests/sync_test.js   (needs PHP 8.1+ with pdo_sqlite, and Playwright with Chromium)
const { chromium } = require('playwright');
const { spawn, execFileSync, spawnSync } = require('child_process');
const crypto = require('crypto');
const zlib = require('zlib');
const fs = require('fs');
const os = require('os');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
const MAIN_PORT = 8093, COPY_PORT = 8094;
const MAIN = `http://127.0.0.1:${MAIN_PORT}`, COPY = `http://127.0.0.1:${COPY_PORT}`;
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'shed-sync-'));
const KEY = crypto.randomBytes(32).toString('hex');
const mainEnv = { ...process.env, SHED_DB_PATH: path.join(tmp, 'main.sqlite'), SHED_SYNC_URL: COPY + '/sync.php', SHED_SYNC_KEY: KEY };
const copyEnv = { ...process.env, SHED_DB_PATH: path.join(tmp, 'copy.sqlite'), SHED_ROLE: 'copy', SHED_SYNC_KEY: KEY };
let failures = 0, passes = 0;
const check = (ok, what) => { if (ok) passes++; else failures++; console.log((ok ? 'PASS ' : 'FAIL ') + what); };
const sqlIn = (env) => (q, p = []) => JSON.parse(execFileSync('php', [path.join(ROOT, 'tests/sql.php'), q, JSON.stringify(p)], { env }).toString());
const mainSql = sqlIn(mainEnv), copySql = sqlIn(copyEnv);
const sync = (args = [], env = mainEnv) => {
  const r = spawnSync('php', [path.join(ROOT, 'tools/sync.php'), ...args], { env });
  return r.stdout.toString().trim();
};

(async () => {
  const servers = [
    spawn('php', ['-S', `127.0.0.1:${MAIN_PORT}`, '-t', path.join(ROOT, 'public')], { env: mainEnv, stdio: 'ignore' }),
    spawn('php', ['-S', `127.0.0.1:${COPY_PORT}`, '-t', path.join(ROOT, 'public')], { env: copyEnv, stdio: 'ignore' }),
  ];
  await new Promise((r) => setTimeout(r, 800));
  let browser;
  try {
    mainSql('SELECT 1');
    const today = Number(execFileSync('php', ['-r', "echo date('N');"]).toString());
    mainSql("UPDATE sessions SET weekday = ?, start_time = '00:00', end_time = '23:59' WHERE name LIKE 'Saturday%'", [today]);
    mainSql("UPDATE settings SET value = '0' WHERE key = 'osk'");
    browser = await chromium.launch();
    const errs = [];

    // The backup copy before anything has arrived
    const cp = await browser.newPage();
    cp.on('pageerror', (e) => errs.push(e.message));
    await cp.goto(COPY + '/');
    check((await cp.textContent('h1')) === 'Backup copy' && !(await cp.$('#s-home')), 'the backup copy has no sign-in screen, just a note saying what it is');
    check(copySql('SELECT COUNT(*) n FROM members')[0].n === 0 && copySql('SELECT COUNT(*) n FROM admins')[0].n === 0,
      'a new backup copy starts empty (no starter accounts or test people)');
    await cp.goto(COPY + '/admin/');
    check((await cp.textContent('main')).includes('Nothing has arrived from the Shed PC yet'), 'its admin pages say they are waiting for the first copy (no account set-up)');
    const lookup = await cp.request.post(COPY + '/api.php?action=lookup', { data: { first_name: 'Dave', postcode: '2AB', kind: 'member' } });
    check(lookup.status() === 403, 'nobody can sign in on the backup copy');
    check((await (await cp.request.get(COPY + '/api.php?action=status')).json()).copy === true, 'it still answers the status check that the nightly update uses');

    // Main copy: Dave signs in
    const kiosk = await browser.newPage({ viewport: { width: 1024, height: 768 } });
    kiosk.on('pageerror', (e) => errs.push(e.message));
    await kiosk.goto(MAIN + '/');
    await kiosk.waitForSelector('#s-home:not([hidden])');
    const signIn = async (first, pc) => {
      await kiosk.click('#s-home [data-mode=member]');
      await kiosk.fill('#first', first); await kiosk.fill('#pc', pc); await kiosk.click('#f-login button');
      await kiosk.waitForSelector('#s-food:not([hidden]), #s-hs:not([hidden])');
      if (await kiosk.isVisible('#s-food')) await kiosk.click('text=Bacon on toast');
      await kiosk.click('#agree'); await kiosk.click('#confirm');
      await kiosk.waitForSelector('#s-done:not([hidden])');
      await kiosk.click('#s-done [data-cancel]');
      await kiosk.waitForSelector('#s-home:not([hidden])');
    };
    await signIn('Dave', '2AB');
    await signIn('John', '8LS');
    check(sync([], { ...mainEnv, SHED_SYNC_URL: '' }).includes('not set up'), 'without a sync_url nothing is sent');
    check(sync(['--status'], { ...mainEnv, SHED_SYNC_URL: '' }).includes('No backup copy is set up'), 'the status says no backup copy is set up');
    check(sync([], { ...mainEnv, SHED_SYNC_URL: 'http://example.com/sync.php' }).includes('https://'), 'plain http:// to an internet address is refused');

    let out = sync();
    check(out.includes('Sent everything'), 'the first message sends everything: ' + out);
    check(copySql('SELECT COUNT(*) n FROM members')[0].n === mainSql('SELECT COUNT(*) n FROM members')[0].n
      && copySql('SELECT COUNT(*) n FROM signins')[0].n === 2 && copySql('SELECT COUNT(*) n FROM admins')[0].n === 4, 'people, sign-ins and admin accounts are copied');
    out = sync();
    check(out.includes('Still in touch'), 'with nothing new it just says it is still in touch: ' + out);

    // In a fire: an admin opens the backup copy
    await cp.goto(COPY + '/admin/');
    await cp.fill('input[name=username]', 'chair'); await cp.fill('input[name=password]', 'shed2026'); await cp.click('button.primary');
    check((await cp.textContent('h1')) === "Who's here", 'admins sign in with their Shed username and password, and land on Who\'s here');
    const here = await cp.textContent('table.here');
    check(here.includes('Dave Le Page') && here.includes('John Mahy'), 'Who\'s here on the backup copy lists the people at the Shed');
    await cp.click('#show-all-contacts');
    check((await cp.textContent('table.here')).includes('Sue Le Page (wife)') && (await cp.textContent('table.here')).includes('sweets in his jacket'),
      'their emergency contacts and notes are there');
    const banner = await cp.textContent('.copy-banner');
    check(banner.includes('Backup copy') && banner.includes('just now') && !(await cp.$('.copy-banner.stale')), 'every page says it is the backup copy and how up to date it is');
    check(!(await cp.$('main button:has-text("Sign out")')) && !(await cp.$('text=Sign everyone out')) && !(await cp.$('text=Start an extra session')),
      'no buttons that would change anything');
    const csrf = await cp.getAttribute('input[name=csrf]', 'value').catch(() => null);
    const tok = csrf || (await cp.evaluate(() => (document.querySelector('input[name=csrf]') || {}).value || ''));
    await cp.request.post(COPY + '/admin/?p=here', { form: { csrf: tok, action: 'signout_all' } });
    check(copySql("SELECT COUNT(*) n FROM signins WHERE signout_time = ''")[0].n === 2, 'changes sent to the backup copy by hand are refused');
    await cp.goto(COPY + '/admin/?p=members');
    check((await cp.textContent('main')).includes('Mike Robin'), 'the other admin pages can be read');

    // Back at the Shed: Dave leaves, someone is removed, a committee photo is added
    await kiosk.click('#s-home [data-mode=signout]');
    await kiosk.fill('#first', 'Dave'); await kiosk.fill('#pc', '2AB'); await kiosk.click('#f-login button');
    await kiosk.waitForSelector('#s-done:not([hidden])');
    mainSql("DELETE FROM members WHERE first_name = 'Tony'");
    execFileSync('php', ['-r', `require '${ROOT}/lib/bootstrap.php';
      $im = imagecreatetruecolor(50, 50); ob_start(); imagejpeg($im); $j = ob_get_clean();
      $q = db()->prepare("UPDATE admins SET photo = ?, photo_at = 'x', member_id = 1 WHERE username = 'chair'");
      $q->bindValue(1, $j, PDO::PARAM_LOB); $q->execute();
      set_setting('site_name', 'Shed Guernsey'); set_setting('last_cron', '123');`], { env: mainEnv });
    out = sync();
    check(/Sent \d+ changes/.test(out), 'later messages send only what changed: ' + out);
    check(copySql("SELECT signout_time FROM signins WHERE member_name = 'Dave Le Page'")[0].signout_time !== '', 'signing out reaches the backup copy');
    check(copySql("SELECT COUNT(*) n FROM members WHERE first_name = 'Tony'")[0].n === 0, 'removing a person reaches it too');
    check(copySql("SELECT hex(photo) h FROM admins WHERE username = 'chair'")[0].h === mainSql("SELECT hex(photo) h FROM admins WHERE username = 'chair'")[0].h,
      'committee photos are copied exactly');
    check(copySql("SELECT value FROM settings WHERE key = 'site_name'")[0].value === 'Shed Guernsey', 'settings are copied');
    check(copySql("SELECT COUNT(*) n FROM settings WHERE key = 'last_cron' AND value = '123'")[0].n === 0, "each computer's own settings are left alone");
    await cp.goto(COPY + '/admin/?p=here');
    check(!(await cp.textContent('main')).includes('Dave Le Page') || (await cp.textContent('h2:has-text("Signed out today") + table')).includes('Dave'),
      'Who\'s here on the backup copy moves Dave to "Signed out today"');

    // Problems
    out = sync([], { ...mainEnv, SHED_SYNC_KEY: 'x'.repeat(40) });
    check(out.includes('keys on the two computers do not match'), 'a wrong key is refused: ' + out);
    check(sync(['--status']).includes('Last problem'), 'and the problem is shown in the status');
    mainSql("UPDATE sync_state SET value = ? WHERE key = 'last_ok_at'", [String(Math.floor(Date.now() / 1000) - 3600)]);
    const ad = await browser.newPage();
    await ad.goto(MAIN + '/admin/');
    await ad.fill('input[name=username]', 'chair'); await ad.fill('input[name=password]', 'shed2026'); await ad.click('button.primary');
    check((await ad.textContent('body')).includes('has not been reached since'), 'Shed admins are warned when the backup copy has not been reached for a while');
    await ad.goto(MAIN + '/admin/?p=settings');
    check((await ad.textContent('#backup-copy')).includes('127.0.0.1') && (await ad.textContent('#backup-copy')).includes('Last problem'),
      'the Settings page shows the backup copy and the last problem');
    await ad.click('#backup-copy button:has-text("Send now")');
    check((await ad.textContent('.flash')).includes('Still in touch') || (await ad.textContent('.flash')).includes('Sent'), '"Send now" sends straight away');
    check(!(await ad.textContent('body')).includes('has not been reached since'), 'and the warning goes');

    // A forged, replayed or out-of-order message
    const post = async (msg, time = Math.floor(Date.now() / 1000), key = KEY) => {
      const body = zlib.gzipSync(JSON.stringify(msg));
      const sig = crypto.createHmac('sha256', key).update(Buffer.concat([Buffer.from(time + '\n'), body])).digest('hex');
      const r = await cp.request.post(COPY + '/sync.php', { data: body, headers: { 'Content-Type': 'application/octet-stream', 'X-Sync-Time': String(time), 'X-Sync-Signature': sig } });
      return [r.status(), await r.json()];
    };
    const st = Object.fromEntries(copySql('SELECT key, value FROM sync_state').map((r) => [r.key, r.value]));
    const base = { v: 1, source_id: st.source_id, from_seq: Number(st.last_seq), to_seq: Number(st.last_seq), full: false, main_time: '' };
    let [code, ans] = await post({ ...base, sent_at: '1.0', changes: [] });
    check(code === 409 && !ans.ok, 'an old message sent again is ignored');
    [code] = await post({ ...base, sent_at: String(Date.now() / 1000), changes: [] }, Math.floor(Date.now() / 1000) - 3600);
    check(code === 401, 'a message with a time far off is refused');
    [code] = await post({ ...base, sent_at: String(Date.now() / 1000), full: true, tables: {} }, undefined, 'y'.repeat(64));
    check(code === 401 && copySql('SELECT COUNT(*) n FROM members')[0].n > 0, 'a message signed with another key changes nothing');
    [code, ans] = await post({ ...base, to_seq: base.to_seq + 50, sent_at: String(Date.now() / 1000), changes: [{ t: 'members', k: '1', row: { id: 1, first_name: 'Dave', last_name: 'Le Page', postcode: 'GY1 2AB', created_at: 'x', shoe_size: 9 } }] });
    check(code === 200 && ans.note.includes('members.shoe_size'), 'columns the backup copy does not have yet are skipped, with a note');
    // That message jumped ahead, so the main copy's next one no longer follows on: it sends everything again.
    mainSql("UPDATE members SET phone = '01481 111111' WHERE first_name = 'Mike'");
    out = sync();
    check(out.includes('Sent everything') && copySql("SELECT phone FROM members WHERE first_name = 'Mike'")[0].phone === '01481 111111',
      'if a message was missed, the backup copy asks for everything and gets it: ' + out);

    // Out of date
    copySql("UPDATE sync_state SET value = ? WHERE key = 'last_received_at'", [String(Math.floor(Date.now() / 1000) - 7200)]);
    await cp.goto(COPY + '/admin/?p=here');
    check(!!(await cp.$('.copy-banner.stale')) && (await cp.textContent('.copy-banner')).includes('may be out of date'),
      'if the Shed PC has not been in touch for over 10 minutes, the backup copy says the list may be out of date');
    check(execFileSync('php', [path.join(ROOT, 'tools/cron.php')], { env: copyEnv }).toString().includes('Nothing due'), 'the backup copy never sends the email reports');
    check(sync([], copyEnv).includes('This is the backup copy'), 'the sync tool on the backup copy just says when it last heard from the Shed');
    check(errs.length === 0, 'no JavaScript errors ' + errs.join(' '));
  } catch (e) {
    failures++; console.log('FAIL (crash) ' + e.stack);
  } finally {
    if (browser) await browser.close();
    servers.forEach((s) => s.kill());
    fs.rmSync(tmp, { recursive: true, force: true });
    console.log(`\n${passes} passed, ${failures} failed`);
    process.exit(failures ? 1 : 0);
  }
})();
