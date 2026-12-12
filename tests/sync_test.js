// Two copies test: the Shed PC and a second copy (e.g. a web server at home, behind a reverse proxy), both in use.
// Also: the sign-in screen only at the Shed, and the second copy only from Guernsey.
// Run:  node tests/sync_test.js   (needs PHP 8.1+ with pdo_sqlite, and Playwright with Chromium)
const { chromium } = require('playwright');
const { spawn, execFileSync, spawnSync, execFile } = require('child_process');
const crypto = require('crypto');
const http = require('http');
const zlib = require('zlib');
const fs = require('fs');
const os = require('os');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
const SHED_PORT = 8093, HOME_PORT = 8094, FAKE_PORT = 8095;
const SHED = `http://127.0.0.1:${SHED_PORT}`, HOME = `http://127.0.0.1:${HOME_PORT}`;
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'shed-sync-'));
const KEY = crypto.randomBytes(32).toString('hex');
// Pretend country list: 203.0.113.0/24 is in Guernsey, 198.51.100.0/24 is not.
const geoFile = path.join(tmp, 'geo.json');
fs.writeFileSync(geoFile, JSON.stringify({ countries: ['GG'], made: '2026-12', v4: [['cb007100', 'cb0071ff', 'GG']], v6: [] }));
const shedEnv = { ...process.env, SHED_DB_PATH: path.join(tmp, 'shed.sqlite'), SHED_SYNC_URL: HOME + '/sync.php', SHED_SYNC_KEY: KEY };
// The second copy: behind a reverse proxy on the same machine, Guernsey only, no sign-in screen on its own network.
const homeEnv = { ...process.env, SHED_DB_PATH: path.join(tmp, 'home.sqlite'), SHED_SYNC_KEY: KEY, SHED_TRUSTED_PROXIES: '127.0.0.1',
  SHED_GEO_COUNTRIES: 'GG', SHED_GEO_FILE: geoFile, SHED_KIOSK_LOCAL: '0' };
let failures = 0, passes = 0;
const check = (ok, what) => { if (ok) passes++; else failures++; console.log((ok ? 'PASS ' : 'FAIL ') + what); };
const sqlIn = (env) => (q, p = []) => JSON.parse(execFileSync('php', [path.join(ROOT, 'tests/sql.php'), q, JSON.stringify(p)], { env }).toString());
const shedSql = sqlIn(shedEnv), homeSql = sqlIn(homeEnv);
const php = (env, code) => execFileSync('php', ['-r', `require '${ROOT}/lib/bootstrap.php'; ${code}`], { env }).toString();
const sync = (args = [], env = shedEnv) => spawnSync('php', [path.join(ROOT, 'tools/sync.php'), ...args], { env }).stdout.toString().trim();
const n = (sql, q) => sql(q)[0].n;
const tick = () => new Promise((r) => setTimeout(r, 15)); // so the next change is later to the millisecond

(async () => {
  const servers = [
    spawn('php', ['-S', `127.0.0.1:${SHED_PORT}`, '-t', path.join(ROOT, 'public')], { env: shedEnv, stdio: 'ignore' }),
    spawn('php', ['-S', `127.0.0.1:${HOME_PORT}`, '-t', path.join(ROOT, 'public')], { env: homeEnv, stdio: 'ignore' }),
  ];
  await new Promise((r) => setTimeout(r, 800));
  let browser, fake;
  try {
    shedSql('SELECT 1');
    const today = Number(execFileSync('php', ['-r', "echo date('N');"]).toString());
    shedSql("UPDATE sessions SET weekday = ?, start_time = '00:00', end_time = '23:59' WHERE name LIKE 'Saturday%'", [today]);
    shedSql("UPDATE settings SET value = '0' WHERE key = 'osk'");
    browser = await chromium.launch();
    const errs = [];
    // Visitors to the second copy come through the reverse proxy, which passes on their address.
    const from = async (ip) => {
      const ctx = await browser.newContext({ extraHTTPHeaders: ip ? { 'X-Forwarded-For': ip } : {}, viewport: { width: 1024, height: 768 } });
      const p = await ctx.newPage();
      p.on('pageerror', (e) => errs.push(e.message));
      return p;
    };

    // ----- Who may reach the second copy -----
    const lan = await from('192.168.1.20');
    let r = await lan.goto(HOME + '/admin/');
    check(r.status() === 200 && (await lan.textContent('main')).includes('Nothing has arrived from the Shed PC yet'),
      'a new second copy starts empty and its admin pages say they are waiting for the Shed PC');
    check(n(homeSql, 'SELECT COUNT(*) n FROM members') === 0 && n(homeSql, 'SELECT COUNT(*) n FROM admins') === 0, 'no starter accounts or test people on it');
    const gb = await from('198.51.100.5');
    r = await gb.goto(HOME + '/admin/');
    check(r.status() === 403 && (await gb.textContent('body')).includes('only be used from Guernsey'), 'an address outside Guernsey is turned away');
    const gg = await from('203.0.113.9');
    r = await gg.goto(HOME + '/admin/');
    check(r.status() === 200, 'an address in Guernsey gets in');
    const spoof = await from('203.0.113.9, 198.51.100.5');
    check((await spoof.goto(HOME + '/admin/')).status() === 403, 'a made-up Guernsey address added in front by the visitor does not help');
    const noHeader = await from(null);
    check((await noHeader.goto(HOME + '/admin/')).status() === 403, 'if the proxy passes on no address, nobody is let in (not taken for this computer)');
    check((await gg.goto(HOME + '/')).status() === 403 && (await gg.textContent('h1')) === 'Sign in at the Shed', 'the sign-in screen does not work away from the Shed');
    r = await gg.request.post(HOME + '/api.php?action=lookup', { data: { first_name: 'Dave', postcode: '2AB', kind: 'member' } });
    check(r.status() === 403, 'and nor does its API');
    check((await lan.goto(HOME + '/')).status() === 403, 'nor on the home network, when kiosk_allow_local is off');
    check(php({ ...homeEnv, SHED_GEO_FILE: path.join(tmp, 'none.json') }, "echo json_encode([geo_allowed('203.0.113.9'), geo_allowed('192.168.1.5'), geo_allowed('100.101.1.2')]);")
      === '[false,true,true]', 'with no country list, outside addresses are refused but the home network and Tailscale still work');
    check(php(homeEnv, "echo json_encode(kiosk_entry_addresses('localhost'));").includes('127.0.0.1'), 'a host name (like a No-IP name) is looked up');
    check(php(homeEnv, "echo json_encode([ip_is_local_host('homeserver.local'), ip_is_local_host('pc.tail1234.ts.net'), ip_is_local_host('192.168.1.4'), ip_is_local_host('example.com'), ip_is_local_host('8.8.8.8')]);")
      === '[true,true,true,false,false]', 'plain http is only allowed to local names and addresses');

    // ----- First exchange -----
    const kiosk = await from(null);
    await kiosk.goto(SHED + '/');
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
    check(shedSql('SELECT id FROM signins').every((x) => x.id % 2 === 1), 'new rows on the Shed PC get odd numbers');
    check(sync([], { ...shedEnv, SHED_SYNC_URL: 'http://example.com/sync.php' }).includes('https://'), 'plain http:// to an internet address is refused');
    check(sync(['--status'], { ...shedEnv, SHED_SYNC_KEY: '' }).includes('No second copy'), 'the status says when there is no second copy');

    let out = sync();
    check(out.includes('Swapped everything'), 'the first exchange swaps everything: ' + out);
    check(n(homeSql, 'SELECT COUNT(*) n FROM members') === n(shedSql, 'SELECT COUNT(*) n FROM members')
      && n(homeSql, 'SELECT COUNT(*) n FROM signins') === 2 && n(homeSql, 'SELECT COUNT(*) n FROM admins') === 4, 'people, sign-ins and admin accounts are copied');
    check(sync().includes('Still in touch'), 'with nothing new it just stays in touch');

    // ----- In a fire: an admin opens the second copy from home -----
    await gg.goto(HOME + '/admin/');
    await gg.fill('input[name=username]', 'chair'); await gg.fill('input[name=password]', 'shed2026'); await gg.click('button.primary');
    check((await gg.textContent('main')).includes('only works at the Shed'), 'the shared starter password does not work from outside the Shed\'s network');
    await lan.goto(HOME + '/admin/');
    await lan.fill('input[name=username]', 'chair'); await lan.fill('input[name=password]', 'shed2026'); await lan.click('button.primary');
    check(!!(await lan.$('#logout')), 'it does on the home network (or Tailscale)');
    shedSql("UPDATE admins SET password_hash = ?, starter_password = 0, must_change_password = 0 WHERE username = 'chair'",
      [execFileSync('php', ['-r', "echo password_hash('chair-own-pass1', PASSWORD_DEFAULT);"]).toString()]);
    sync();
    await gg.goto(HOME + '/admin/');
    await gg.fill('input[name=username]', 'chair'); await gg.fill('input[name=password]', 'chair-own-pass1'); await gg.click('button.primary');
    check(!!(await gg.$('#logout')), 'a password changed at the Shed works at home a few seconds later');
    await gg.goto(HOME + '/admin/?p=here');
    const main = await gg.textContent('main');
    check(main.includes('Dave Le Page') && main.includes('John Mahy'), "Who's here on the second copy lists the people at the Shed");
    check(main.includes('Last in touch with the Shed PC') && !(await gg.$('main p.flash.error')), 'and says when it was last in touch with the Shed PC');
    await gg.click('#show-all-contacts');
    check((await gg.textContent('table.here')).includes('Sue Le Page (wife)'), 'with their emergency contacts');

    // ----- Changes on the second copy go back to the Shed -----
    const daveRow = await gg.$('tr:has-text("Dave Le Page")');
    await Promise.all([gg.waitForNavigation(), (await daveRow.$('button:has-text("Sign out")')).click()]);
    check(homeSql("SELECT signout_time FROM signins WHERE member_name = 'Dave Le Page'")[0].signout_time !== '', 'an admin can sign someone out on the second copy');
    const evenId = Number(php(homeEnv, "echo insert_row('members', ['first_name' => 'Home', 'last_name' => 'Person', 'postcode' => 'GY1 1AA', 'created_at' => date('Y-m-d H:i:s')]);"));
    const oddId = Number(php(shedEnv, "echo insert_row('members', ['first_name' => 'Shed', 'last_name' => 'Person', 'postcode' => 'GY2 2BB', 'created_at' => date('Y-m-d H:i:s')]);"));
    check(evenId % 2 === 0 && oddId % 2 === 1, `people added on both at once get even (${evenId}) and odd (${oddId}) numbers`);
    php(homeEnv, `$im = imagecreatetruecolor(50, 50); ob_start(); imagejpeg($im); $j = ob_get_clean();
      $q = db()->prepare("UPDATE admins SET photo = ?, photo_at = 'x' WHERE username = 'chair'"); $q->bindValue(1, $j, PDO::PARAM_LOB); $q->execute();
      set_setting('site_name', 'Shed Guernsey'); set_setting('last_cron', '123');`);
    out = sync();
    check(/Sent \d+ changes?, received [1-9]/.test(out), 'the next exchange sends and receives just the changes: ' + out);
    check(shedSql("SELECT signout_time FROM signins WHERE member_name = 'Dave Le Page'")[0].signout_time !== '', 'signing out on the second copy reaches the Shed');
    check(n(shedSql, "SELECT COUNT(*) n FROM members WHERE first_name IN ('Home', 'Shed')") === 2
      && n(homeSql, "SELECT COUNT(*) n FROM members WHERE first_name IN ('Home', 'Shed')") === 2, 'both new people are on both computers: no clash');
    check(homeSql("SELECT hex(photo) h FROM admins WHERE username = 'chair'")[0].h === shedSql("SELECT hex(photo) h FROM admins WHERE username = 'chair'")[0].h,
      'a committee photo added at home reaches the Shed exactly');
    check(shedSql("SELECT value FROM settings WHERE key = 'site_name'")[0].value === 'Shed Guernsey', 'settings changed at home reach the Shed');
    check(n(shedSql, "SELECT COUNT(*) n FROM settings WHERE key = 'last_cron' AND value = '123'") === 0, "each computer's own settings are left alone");

    // ----- The same thing changed on both: the most recent change wins -----
    shedSql("UPDATE members SET phone = 'shed first' WHERE first_name = 'Mike'"); await tick();
    homeSql("UPDATE members SET phone = 'home later' WHERE first_name = 'Mike'"); await tick();
    homeSql("UPDATE members SET notes = 'home first' WHERE first_name = 'John'"); await tick();
    shedSql("UPDATE members SET notes = 'shed later' WHERE first_name = 'John'");
    sync();
    const both = (q) => [shedSql(q)[0], homeSql(q)[0]].map((x) => Object.values(x)[0]);
    check(both("SELECT phone FROM members WHERE first_name = 'Mike'").every((v) => v === 'home later'), "changed at the Shed, then at home: home's change is kept on both");
    check(both("SELECT notes FROM members WHERE first_name = 'John'").every((v) => v === 'shed later'), "changed at home, then at the Shed: the Shed's change is kept on both");

    // ----- Removing -----
    homeSql("DELETE FROM members WHERE first_name = 'Home'");
    shedSql("DELETE FROM members WHERE first_name = 'Tony'");
    sync();
    check(n(shedSql, "SELECT COUNT(*) n FROM members WHERE first_name = 'Home'") === 0, 'removing a person at home removes them at the Shed');
    check(n(homeSql, "SELECT COUNT(*) n FROM members WHERE first_name = 'Tony'") === 0, 'and the other way round');
    check(n(shedSql, 'SELECT COUNT(*) n FROM members') === n(homeSql, 'SELECT COUNT(*) n FROM members'), 'both have the same people');

    // ----- The sign-in screen only at the Shed -----
    const ad = await from(null);
    await ad.goto(SHED + '/admin/');
    await ad.fill('input[name=username]', 'chair'); await ad.fill('input[name=password]', 'chair-own-pass1'); await ad.click('button.primary');
    await ad.goto(SHED + '/admin/?p=settings');
    check((await ad.textContent('#kiosk-place')).includes('Your address now: 127.0.0.1'), 'Settings shows "your address now"');
    await ad.fill('#kiosk-place textarea', 'not an address!');
    await ad.click('#kiosk-place button.primary');
    check((await ad.textContent('.flash')).includes('do not look like'), 'nonsense is refused');
    await ad.goto(SHED + '/admin/?p=settings');
    await ad.fill('#kiosk-place textarea', '203.0.113.7\nlocalhost');
    await ad.click('#kiosk-place button.primary');
    check((await ad.textContent('.flash')).includes('203.0.113.7'), "the Shed's address (or No-IP name) is saved");
    sync();
    const shedNet = await from('203.0.113.7');
    r = await shedNet.goto(HOME + '/');
    check(r.status() === 200 && !!(await shedNet.$('#s-home')), "the list reaches the second copy: from the Shed's address, its sign-in screen works (if the Shed PC fails)");
    const neighbour = await from('203.0.113.8');
    check((await neighbour.goto(HOME + '/')).status() === 403, 'another Guernsey address still cannot use the sign-in screen');
    check(php({ ...homeEnv, SHED_GEO_COUNTRIES: 'JE' }, "echo json_encode([geo_allowed('203.0.113.7'), geo_allowed('203.0.113.8')]);") === '[true,false]',
      "the Shed's own address is always let in, whatever the country list says");

    // ----- Who can reach the site: set on the Settings page, for each computer -----
    await gg.goto(HOME + '/admin/?p=settings');
    let card = await gg.textContent('#site-access');
    check(card.includes('Your address: 203.0.113.9, through the reverse proxy at 127.0.0.1'), 'Settings shows the visitor\'s address and the reverse proxy');
    check(await gg.isChecked('#site-access input[value=GG]'), 'the countries from config.php show as ticked');
    await gg.fill('#site-access textarea[name=trusted_proxies]', '');
    await gg.click('#site-access button.primary');
    check((await gg.textContent('.flash')).includes('Not saved: your own address'), 'removing the proxy you are coming through is refused (you would be locked out)');
    await gg.fill('#site-access input[name=countries_other]', 'Guernsey');
    await gg.click('#site-access button.primary');
    check((await gg.textContent('.flash')).includes('do not look right'), 'a country that is not a two-letter code is refused');
    homeSql("INSERT OR REPLACE INTO settings (key, value) VALUES ('trusted_proxies', ''), ('geo_countries', '')");
    await lan.goto(HOME + '/admin/?p=settings');
    check((await lan.textContent('.sync-banner')).includes('reverse proxy that is not set up'), 'a reverse proxy that is not set up is pointed out on every admin page');
    check(n(homeSql, "SELECT COUNT(*) n FROM settings WHERE key = 'trusted_proxies'") === 1 && (await lan.goto(HOME + '/')).status() === 403,
      'and until it is, nobody gets the sign-in screen through it (not even taken for this computer)');
    await lan.goto(HOME + '/admin/?p=settings');
    await lan.click('#site-access button:has-text("as this server\'s reverse proxy")');
    check((await lan.textContent('#site-access')).includes('Your address: 192.168.1.20'), 'one click adds it, and the visitor\'s own address is seen again');
    await lan.check('#site-access input[value=GG]');
    await lan.click('#site-access button.primary');
    check((await lan.textContent('.flash')).includes('Only addresses in GG'), 'Guernsey only can be switched on from the Settings page');
    check((await gb.goto(HOME + '/admin/')).status() === 403 && (await gg.goto(HOME + '/admin/')).status() === 200, 'and it works straight away');
    sync();
    check(n(shedSql, "SELECT COUNT(*) n FROM settings WHERE key IN ('trusted_proxies', 'geo_countries')") === 0,
      'these settings stay on their own computer (the Shed PC is not limited to Guernsey by the home server\'s settings)');
    check(php(homeEnv, "echo json_encode([geo_countries(), trusted_proxies()]);") === '[["GG"],["127.0.0.1"]]', 'and are used instead of config.php once saved');
    out = execFileSync('php', [path.join(ROOT, 'tools/access.php'), '--countries', 'off'], { env: homeEnv }).toString();
    check(out.includes('Any country') && (await gb.goto(HOME + '/admin/')).status() === 200, 'locked out? php tools/access.php --countries off on the server lets everyone in again');
    homeSql("UPDATE settings SET value = 'GG' WHERE key = 'geo_countries'");

    // ----- Problems -----
    out = sync([], { ...shedEnv, SHED_SYNC_KEY: 'x'.repeat(40) });
    check(out.includes('keys on the two computers do not match'), 'a wrong key is refused: ' + out);
    check(sync(['--status']).includes('Last problem'), 'and the problem is shown in the status');
    shedSql("UPDATE sync_state SET value = ? WHERE key = 'last_ok_at'", [String(Math.floor(Date.now() / 1000) - 3600)]);
    await ad.goto(SHED + '/admin/');
    check(((await ad.textContent('.sync-banner').catch(() => '')) || '').includes('Not in touch with the second copy'), 'Shed admins are warned when the second copy has not been reached for a while');
    await ad.goto(SHED + '/admin/?p=settings');
    check((await ad.textContent('#second-copy')).includes('127.0.0.1') && (await ad.textContent('#second-copy')).includes('Last problem'),
      'the Settings page shows the second copy and the last problem');
    await ad.click('#second-copy button:has-text("Swap changes now")');
    check(/Still in touch|Sent|Swapped/.test(await ad.textContent('.flash')), '"Swap changes now" works straight away');
    check(!(await ad.$('.sync-banner')), 'and the warning goes');

    // A fake second copy that answers without the key's signature
    fake = http.createServer((req, res) => { req.resume(); req.on('end', () => { res.setHeader('Content-Type', 'application/json');
      res.end(JSON.stringify({ ok: true, node: 'x', seq: 0, full: true, items: [{ t: 'members', k: '1', ts: 9e15, n: 'z', d: 1, row: null }] })); }); });
    await new Promise((res) => fake.listen(FAKE_PORT, '127.0.0.1', res));
    out = await new Promise((res) => execFile('php', [path.join(ROOT, 'tools/sync.php')], { env: { ...shedEnv, SHED_SYNC_URL: `http://127.0.0.1:${FAKE_PORT}/sync.php` } },
      (e, stdout) => res(String(stdout).trim())));
    check(out.includes('not signed with the right key') && n(shedSql, 'SELECT COUNT(*) n FROM members WHERE id = 1') === 1,
      'an answer not signed with the key is ignored (so a fake second copy cannot change the Shed): ' + out);

    // Forged, replayed or old messages sent to the second copy
    const post = async (msg, time = Math.floor(Date.now() / 1000), key = KEY) => {
      const body = zlib.gzipSync(JSON.stringify(msg));
      const sig = crypto.createHmac('sha256', key).update(Buffer.concat([Buffer.from(time + '\n'), body])).digest('hex');
      const res = await noHeader.request.post(HOME + '/sync.php', { data: body, headers: { 'Content-Type': 'application/octet-stream', 'X-Sync-Time': String(time), 'X-Sync-Signature': sig } });
      const text = await res.text();
      const sigOk = res.headers()['x-sync-signature'] === crypto.createHmac('sha256', KEY).update(res.headers()['x-sync-time'] + '\n' + text).digest('hex');
      return [res.status(), JSON.parse(text), sigOk];
    };
    const st = Object.fromEntries(homeSql('SELECT key, value FROM sync_state').map((x) => [x.key, x.value]));
    const base = { v: 2, node: st.peer_node, peer_node: st.node_id, cursor: 0, full: false, items: [] };
    let [code, ans, sigOk] = await post({ ...base, sent_at: '1.0' });
    check(code === 409 && !ans.ok, 'an old message sent again is ignored (sync.php is reached without a Guernsey address: it checks the key instead)');
    [code] = await post({ ...base, sent_at: String(Date.now() / 1000) }, Math.floor(Date.now() / 1000) - 3600);
    check(code === 401, 'a message with a time far off is refused');
    [code] = await post({ ...base, sent_at: String(Date.now() / 1000), items: [{ t: 'members', k: '1', ts: 9e15, n: 'z', d: 1, row: null }] }, undefined, 'y'.repeat(64));
    check(code === 401 && n(homeSql, 'SELECT COUNT(*) n FROM members WHERE id = 1') === 1, 'a message signed with another key changes nothing');
    [code, ans, sigOk] = await post({ ...base, cursor: Number(st.log_floor || 0), sent_at: String(Date.now() / 1000), items: [{ t: 'members', k: '1', ts: Date.now() + 1000, n: 'zz',
      d: 0, row: { id: 1, first_name: 'Dave', last_name: 'Le Page', postcode: 'GY1 2AB', created_at: 'x', shoe_size: 9 } }] });
    check(code === 200 && ans.note.includes('members.shoe_size'), 'columns this copy does not have yet are skipped, with a note');
    check(sigOk, 'the second copy signs its answers');
    sync(['--full']);
    check(shedSql('SELECT created_at FROM members WHERE id = 1')[0].created_at === 'x', 'a full swap settles any difference');

    // The second copy is rebuilt from scratch: everything is sent again
    servers[1].kill();
    await new Promise((res) => setTimeout(res, 300));
    for (const f of fs.readdirSync(tmp)) if (f.startsWith('home.sqlite')) fs.rmSync(path.join(tmp, f));
    servers[1] = spawn('php', ['-S', `127.0.0.1:${HOME_PORT}`, '-t', path.join(ROOT, 'public')], { env: homeEnv, stdio: 'ignore' });
    await new Promise((res) => setTimeout(res, 800));
    homeSql('SELECT 1');
    out = sync();
    check(out.includes('Swapped everything') && n(homeSql, 'SELECT COUNT(*) n FROM members') === n(shedSql, 'SELECT COUNT(*) n FROM members')
      && n(homeSql, 'SELECT COUNT(*) n FROM signins') === n(shedSql, 'SELECT COUNT(*) n FROM signins'), 'a second copy set up afresh gets everything again: ' + out);

    // Out of touch, reports, tools
    homeSql("UPDATE sync_state SET value = ? WHERE key = 'last_received_at'", [String(Math.floor(Date.now() / 1000) - 7200)]);
    const gg2 = await from('203.0.113.9');
    await gg2.goto(HOME + '/admin/');
    await gg2.fill('input[name=username]', 'chair'); await gg2.fill('input[name=password]', 'chair-own-pass1'); await gg2.click('button.primary');
    await gg2.goto(HOME + '/admin/?p=here');
    check(((await gg2.textContent('.sync-banner').catch(() => '')) || '').includes('Not in touch with the Shed PC') && !!(await gg2.$('main p.flash.error')),
      'if the Shed PC has not been in touch for over 10 minutes, the second copy warns that the list may be out of date');
    check(php(homeEnv, "require '" + ROOT + "/lib/reports.php'; echo json_encode(run_due_reports(new DateTimeImmutable('+8 days')));") === '[]', 'only the Shed PC sends the email reports');
    check(sync(['--status'], homeEnv).includes('Last in touch with the Shed PC'), 'the sync tool on the second copy says when it last heard from the Shed');
    check(sync(['--loop', '1'], { ...shedEnv, SHED_SYNC_KEY: '' }) === '', 'the scheduled task does nothing quietly when there is no second copy');

    // Every new row in a copied table goes through insert_row (so the two copies never pick the same number)
    const bad = [];
    for (const dir of ['lib', 'public', 'public/admin', 'tools']) {
      for (const f of fs.readdirSync(path.join(ROOT, dir)).filter((x) => x.endsWith('.php'))) {
        const rel = dir + '/' + f;
        if (['lib/sync.php', 'lib/db.php'].includes(rel)) continue;
        const src = fs.readFileSync(path.join(ROOT, rel), 'utf8');
        if (/INSERT\s+(OR\s+\w+\s+)?INTO\s+(members|sessions|food_options|signins|admins|scheduled_reports|report_log|extra_sessions)\b/i.test(src)) bad.push(rel);
      }
    }
    check(!bad.length, 'every new row in a copied table uses insert_row ' + bad.join(' '));
    check(errs.length === 0, 'no JavaScript errors ' + errs.join(' '));
  } catch (e) {
    failures++; console.log('FAIL (crash) ' + e.stack);
  } finally {
    if (browser) await browser.close();
    if (fake) fake.close();
    servers.forEach((s) => s.kill());
    fs.rmSync(tmp, { recursive: true, force: true });
    console.log(`\n${passes} passed, ${failures} failed`);
    process.exit(failures ? 1 : 0);
  }
})();
