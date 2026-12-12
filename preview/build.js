// Builds the two preview sites from the real system, filled with pretend data (preview/seed.php):
//   out/preview    the lobby screen (index.html, kiosk.html) and clickable admin pages
//   out/committee  the committee overview (index.html) with the lobby screen, admin pages, screenshots and sample emails
// Run:  node preview/build.js      (needs PHP 8.1+ and Playwright with Chromium, like the tests)
// Nothing in the previews is saved or sent: the lobby screen answers itself (kiosk-preview.js) and the admin pages
// are saved copies joined up by admin-preview.js.
const { chromium } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const HERE = __dirname;
const APP = path.resolve(HERE, '..');
const OUT = path.join(HERE, 'out');
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'shed-preview-'));
const env = { ...process.env, SHED_DB_PATH: path.join(tmp, 'demo.sqlite') };
const php = (...a) => execFileSync('php', a, { env }).toString();
const sql = (q) => JSON.parse(php(path.join(APP, 'tests/sql.php'), q, '[]'));
const PORT = 8099;
const BASE = `http://127.0.0.1:${PORT}/admin/`;

// Admin page addresses become file names: ./?p=reports&group=month -> reports-group-month.html
const keyOf = (u) => {
  const q = new URL(u, BASE).searchParams;
  if (q.get('from') === 'kiosk') q.delete('from');
  q.delete('csrf');
  if (!q.get('p')) q.set('p', 'dashboard');
  const pairs = [...q.entries()].filter(([k, v]) => v !== '' && !(k === 'session' && v === '0'))
    .sort((a, b) => (a[0] === 'p' ? -1 : b[0] === 'p' ? 1 : a[0].localeCompare(b[0])));
  return pairs.map(([k, v]) => k + '=' + v).join('&');
};
const fileOf = (key) => key === 'login' ? 'login.html'
  : key.startsWith('post:') ? key.slice(5).replace(/:/g, '-') + '.html'
  : key.replace(/^p=/, '').replace(/[&=]/g, '-').replace(/[^a-z0-9-]/gi, '') + '.html';

(async () => {
  fs.rmSync(OUT, { recursive: true, force: true });
  php('-r', `require '${APP}/lib/bootstrap.php'; db();`);
  console.log(php(path.join(HERE, 'seed.php')).trim());
  // Email off in the copies (nothing is sent), on-screen keyboard on.
  php('-r', `require '${APP}/lib/bootstrap.php'; set_setting('mail_mode','off'); set_setting('osk','1');`);
  const today = php('-r', "echo date('l j F Y');");

  // Sample emails, made by the real report code.
  const lastSat = php('-r', "echo date('Y-m-d', strtotime('last saturday', strtotime('tomorrow')));");
  const emails = JSON.parse(php('-r', `require '${APP}/lib/bootstrap.php'; require '${APP}/lib/reports.php';
    $m = db()->query("SELECT * FROM scheduled_reports WHERE frequency='monthly'")->fetch();
    $from = date('Y-m-01', strtotime('first day of last month')); $to = date('Y-m-t', strtotime('last day of last month'));
    echo json_encode(['session' => session_report_text(session_by_id(2), '${lastSat}'), 'monthly' => period_report_text($m, $from, $to)]);`));

  const server = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', path.join(APP, 'public')], { env, stdio: 'ignore' });
  await new Promise((r) => setTimeout(r, 800));
  const b = await chromium.launch();
  try {
    // 1. Admin pages, opened from the lobby screen (so they have the on-screen keyboard).
    const p = await b.newPage({ viewport: { width: 1280, height: 900 } });
    const pages = {};
    const save = async (key) => { pages[key] = await p.content(); };
    await p.goto(BASE + '?from=kiosk');
    await save('login');
    await p.fill('input[name=username]', 'chair'); await p.fill('input[name=password]', 'shed2026'); await p.click('button.primary');
    const queue = ['p=dashboard', 'p=here', 'p=members&show=all', 'p=members&show=inactive', 'p=members&type=member', 'p=members&type=volunteer',
      'p=members&type=visitor', 'p=member', 'p=signins&demo=1', 'p=reports&group=month', 'p=reports&group=day', 'p=reports&session=1',
      'p=reports&session=2', 'p=reports&group=month&session=1', 'p=reports&group=month&session=2'];
    const seen = new Set();
    while (queue.length && seen.size < 200) {
      const key = queue.shift();
      if (seen.has(key)) continue;
      seen.add(key);
      await p.goto(BASE + '?' + key);
      await save(key);
      for (const h of await p.$$eval('a[href]', (as) => as.map((a) => a.getAttribute('href')))) {
        if (!h.startsWith('./') || /csv=1|p=logout/.test(h)) continue;
        const k = keyOf(h);
        if (!seen.has(k)) queue.push(k);
      }
    }
    // Results of the "Preview" buttons (form posts in the real system).
    for (const id of [1, 2]) {
      await p.goto(BASE + '?p=session&id=' + id);
      await p.click('button[value=report_preview]');
      await save('post:session:' + id + ':report_preview');
    }
    await p.goto(BASE + '?p=schedules');
    for (const id of [...new Set(await p.$$eval('form input[name=id]', (xs) => xs.map((x) => x.value).filter((v) => v !== '0')))]) {
      await p.goto(BASE + '?p=schedules');
      await p.click(`form:has(input[name=id][value="${id}"]) button[value=preview]`);
      await save('post:schedules:' + id + ':preview');
    }
    const map = {};
    for (const key of Object.keys(pages)) map[key] = fileOf(key);
    const adminFiles = {};
    for (const [key, html] of Object.entries(pages)) {
      adminFiles[map[key]] = html
        .replace(/ data-kiosk-idle="\d+"/, '')
        .replace(/<div class="osk"[^>]*>[\s\S]*?<\/div><\/body>/, '</body>')
        .replace(/href="\.\.\/"/g, 'href="../kiosk.html"')
        .replace(/\?v=\d+/g, '')
        .replace('</head>', '<link rel="stylesheet" href="preview.css"><script>window.PREVIEW_KEY = ' + JSON.stringify(key)
          + '; window.PREVIEW_DATE = ' + JSON.stringify(today) + ';</script><script src="map.js"></script><script src="preview.js" defer></script></head>');
    }
    adminFiles['map.js'] = 'window.PREVIEW_MAP = ' + JSON.stringify(map, null, 1) + ';\n';
    adminFiles['preview.js'] = fs.readFileSync(path.join(HERE, 'admin-preview.js'), 'utf8');
    adminFiles['preview.css'] = fs.readFileSync(path.join(HERE, 'admin-preview.css'), 'utf8');
    console.log(Object.keys(pages).length + ' admin pages saved');

    // 2. Screenshots for the committee overview.
    const shotsDir = path.join(OUT, 'committee', 'shots');
    fs.mkdirSync(shotsDir, { recursive: true });
    const sp = await b.newPage({ viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2 });
    await sp.goto(BASE);
    await sp.fill('input[name=username]', 'chair'); await sp.fill('input[name=password]', 'shed2026'); await sp.click('button.primary');
    const shots = [['today', '?p=dashboard', 1250], ['whos-here', '?p=here', 1250, '#show-all-contacts'], ['people', '?p=members', 1150],
      ['person', '?p=member&id=3', 1450], ['session', '?p=session&id=2', 1500], ['reports', '?p=reports', 1500], ['admins', '?p=admins', 1250, null, '.committee-cards'], ['settings', '?p=settings', 1700]];
    for (const [name, q, h, click, scrollTo] of shots) {
      await sp.setViewportSize({ width: 1280, height: h });
      await sp.goto(BASE + q);
      if (click) await sp.click(click);
      if (scrollTo) await sp.evaluate((sel) => window.scrollTo(0, document.querySelector(sel).getBoundingClientRect().top + window.scrollY - 140), scrollTo);
      await sp.screenshot({ path: path.join(shotsDir, name + '.jpg'), type: 'jpeg', quality: 80 });
    }

    // 3. The lobby screen: the real page and scripts, with the stand-in server and preview controls.
    const people = sql(`SELECT first_name AS first, last_name AS last, postcode, email, member_type AS type, emergency_name AS ename,
      emergency_phone AS ephone, address FROM members WHERE id <= 10 OR member_type = 'visitor' ORDER BY id`);
    const st = Object.fromEntries(sql("SELECT key, value FROM settings WHERE key LIKE 'hs_%'").map((r) => [r.key, r.value]));
    // Committee members: those not in the people to try are in if the pretend data has them in today (Barry, Clive); Steve joins the bar when he signs in.
    const committee = sql(`SELECT m.first_name AS first, m.last_name AS last, a.photo IS NOT NULL AS has_photo, a.id,
      EXISTS (SELECT 1 FROM signins s WHERE s.member_id = m.id AND s.signin_date = date('now', 'localtime') AND s.signout_time = '') AS is_in FROM admins a
      JOIN members m ON m.id = a.member_id WHERE a.on_screen = 1 ORDER BY m.first_name`).map((c) => Object.assign(c, {
      photo: c.has_photo ? 'data:image/jpeg;base64,' + php('-r', `require '${APP}/lib/bootstrap.php'; $q = db()->prepare('SELECT photo FROM admins WHERE id = ?'); $q->execute([${Number(c.id)}]); echo base64_encode($q->fetchColumn());`) : '',
    }));
    const data = { people, committee, food: ['Bacon on toast', 'Bacon in bread'], hs_title: st.hs_title, hs_text: st.hs_text,
      hs_visitor_title: st.hs_visitor_title, hs_visitor_text: st.hs_visitor_text,
      next_wed: php('-r', "echo date('j F', strtotime('next wednesday'));") };
    const asset = (f) => fs.readFileSync(path.join(APP, 'public/assets', f), 'utf8');
    const inlineJs = (s) => '<script>' + s.replace(/<\/script/gi, '<\\/script') + '</script>';
    let k = php(path.join(APP, 'public/index.php'));
    k = k.replace(/<title>[^<]*<\/title>/, '<title>Shed sign-in preview</title>')
      .replace(/<link rel="manifest"[^>]*>\s*/, '').replace(/<link rel="apple-touch-icon"[^>]*>\s*/, '')
      .replace(/<link rel="stylesheet" href="assets\/kiosk\.css[^"]*">/, () => '<style>' + asset('kiosk.css') + '\n' + fs.readFileSync(path.join(HERE, 'kiosk-preview.css'), 'utf8') + '</style>')
      .replace(/<link rel="stylesheet" href="assets\/osk\.css[^"]*">/, () => '<style>' + asset('osk.css') + '</style>')
      .replace(/<script src="assets\/osk\.js[^"]*"><\/script>/, () => fs.readFileSync(path.join(HERE, 'kiosk-preview-bar.html'), 'utf8')
        + inlineJs('window.PREVIEW = ' + JSON.stringify(data) + ';') + inlineJs(fs.readFileSync(path.join(HERE, 'kiosk-preview.js'), 'utf8'))
        + inlineJs(asset('osk.js')))
      .replace(/<script src="assets\/kiosk\.js[^"]*"><\/script>/, () => inlineJs(asset('kiosk.js')));
    if (/src="assets\/(kiosk|osk)|href="assets\/(kiosk|osk)/.test(k)) throw new Error('lobby screen: an asset was not inlined');

    // 4. Write both sites.
    const assets = ['admin.css', 'admin.js', 'osk.css', 'osk.js', 'icon.svg'];
    for (const site of ['preview', 'committee']) {
      const dir = path.join(OUT, site);
      fs.mkdirSync(path.join(dir, 'admin'), { recursive: true });
      fs.mkdirSync(path.join(dir, 'assets'), { recursive: true });
      for (const [f, html] of Object.entries(adminFiles)) fs.writeFileSync(path.join(dir, 'admin', f), html);
      for (const f of assets) fs.copyFileSync(path.join(APP, 'public/assets', f), path.join(dir, 'assets', f));
      fs.writeFileSync(path.join(dir, 'kiosk.html'), k);
    }
    fs.writeFileSync(path.join(OUT, 'preview', 'index.html'), k);
    fs.writeFileSync(path.join(tmp, 'emails.json'), JSON.stringify(emails));
    execFileSync('python3', [path.join(HERE, 'committee.py'), path.join(tmp, 'emails.json'), path.join(OUT, 'committee', 'index.html')]);
    console.log('Built ' + OUT + '/preview and ' + OUT + '/committee');
  } finally {
    await b.close();
    server.kill();
    fs.rmSync(tmp, { recursive: true, force: true });
  }
})().catch((e) => { console.error(e); process.exit(1); });
