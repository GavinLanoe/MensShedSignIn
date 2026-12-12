<?php
// Database: SQLite file, created and filled with starter data on first use.
declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    global $CONFIG;
    $path = $CONFIG['db_path'];
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0770, true);
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    migrate($pdo);
    // A backup copy gets everything from the main copy, so it starts empty (no starter accounts or test people).
    if (sync_mode() !== 'second' && !$pdo->query("SELECT 1 FROM settings WHERE key = 'seeded'")->fetch()) {
        seed($pdo);
    }
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $pdo->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS members (
        id          INTEGER PRIMARY KEY,
        first_name  TEXT NOT NULL,
        last_name   TEXT NOT NULL DEFAULT '',
        postcode    TEXT NOT NULL,
        email       TEXT NOT NULL DEFAULT '',
        phone       TEXT NOT NULL DEFAULT '',
        member_type TEXT NOT NULL DEFAULT 'visitor',
        active      INTEGER NOT NULL DEFAULT 1,
        notes       TEXT NOT NULL DEFAULT '',
        created_at  TEXT NOT NULL,
        emergency_name  TEXT NOT NULL DEFAULT '',
        emergency_phone TEXT NOT NULL DEFAULT '',
        emergency_note  TEXT NOT NULL DEFAULT '',
        source      TEXT NOT NULL DEFAULT '',       -- 'kiosk' or 'kiosk-demo' if they added themselves at the screen
        address     TEXT NOT NULL DEFAULT ''        -- postal address (without the postcode)
    );
    CREATE TABLE IF NOT EXISTS sessions (
        id           INTEGER PRIMARY KEY,
        name         TEXT NOT NULL,
        weekday      INTEGER NOT NULL,          -- 1 = Monday ... 7 = Sunday
        start_time   TEXT NOT NULL,             -- 'HH:MM'
        end_time     TEXT NOT NULL,
        food_enabled INTEGER NOT NULL DEFAULT 0,
        active       INTEGER NOT NULL DEFAULT 1,
        report_enabled      INTEGER NOT NULL DEFAULT 0,  -- email a summary after the session closes
        report_admin_ids    TEXT NOT NULL DEFAULT '',    -- '1,3': admins who receive it
        report_extra_emails TEXT NOT NULL DEFAULT ''     -- other addresses, comma separated
    );
    CREATE TABLE IF NOT EXISTS food_options (
        id         INTEGER PRIMARY KEY,
        session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE,
        name       TEXT NOT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        active     INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE IF NOT EXISTS signins (
        id              INTEGER PRIMARY KEY,
        member_id       INTEGER REFERENCES members(id) ON DELETE SET NULL,
        member_name     TEXT NOT NULL,
        session_id      INTEGER REFERENCES sessions(id) ON DELETE SET NULL,
        session_name    TEXT NOT NULL,
        signin_date     TEXT NOT NULL,          -- 'YYYY-MM-DD' local time
        signin_time     TEXT NOT NULL,          -- 'HH:MM:SS'
        food_choice     TEXT NOT NULL DEFAULT '',
        agreed_hs       INTEGER NOT NULL DEFAULT 0,
        email_requested INTEGER NOT NULL DEFAULT 0,
        email_status    TEXT NOT NULL DEFAULT '',
        demo            INTEGER NOT NULL DEFAULT 0,
        person_type     TEXT NOT NULL DEFAULT '',   -- member | volunteer | visitor, as they were when signing in
        extra_session_id INTEGER,                   -- set when signed in during an extra session
        signout_time    TEXT NOT NULL DEFAULT '',   -- 'HH:MM:SS', empty while still in the building
        signout_by      TEXT NOT NULL DEFAULT ''    -- 'self', or the admin who signed them out
    );
    CREATE INDEX IF NOT EXISTS signins_date ON signins(signin_date);
    CREATE INDEX IF NOT EXISTS signins_member ON signins(member_id, signin_date);
    CREATE TABLE IF NOT EXISTS admins (
        id            INTEGER PRIMARY KEY,
        username      TEXT NOT NULL UNIQUE COLLATE NOCASE,
        password_hash TEXT NOT NULL,
        email         TEXT NOT NULL DEFAULT '',
        created_at    TEXT NOT NULL,
        last_login    TEXT,
        must_change_password INTEGER NOT NULL DEFAULT 0,  -- set by hand to force a new password at next sign-in
        starter_password     INTEGER NOT NULL DEFAULT 0,  -- still on the shared starter password
        member_id     INTEGER,                    -- their own record in People (to know when they are in the building)
        on_screen     INTEGER NOT NULL DEFAULT 1, -- show them in the committee bar on the lobby screen when signed in
        photo         BLOB,                       -- small square JPEG for that bar (optional)
        photo_at      TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS settings (
        key   TEXT PRIMARY KEY,
        value TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS scheduled_reports (
        id                  INTEGER PRIMARY KEY,
        name                TEXT NOT NULL,
        frequency           TEXT NOT NULL,              -- weekly | monthly
        send_day            INTEGER NOT NULL DEFAULT 1, -- weekly: 1 = Monday ... 7; monthly: day of month 1-28
        send_time           TEXT NOT NULL DEFAULT '08:00',
        include_names       INTEGER NOT NULL DEFAULT 0, -- list who came, not just numbers
        report_admin_ids    TEXT NOT NULL DEFAULT '',
        report_extra_emails TEXT NOT NULL DEFAULT '',
        active              INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE IF NOT EXISTS report_log (
        id         INTEGER PRIMARY KEY,
        kind       TEXT NOT NULL,                       -- session | scheduled
        ref_id     INTEGER NOT NULL,
        period_key TEXT NOT NULL,                       -- e.g. '2026-12-05' or '2026-11'
        sent_at    TEXT NOT NULL,
        recipients TEXT NOT NULL DEFAULT '',
        status     TEXT NOT NULL DEFAULT '',
        UNIQUE (kind, ref_id, period_key)
    );
    CREATE TABLE IF NOT EXISTS extra_sessions (
        id         INTEGER PRIMARY KEY,
        name       TEXT NOT NULL,
        started_at TEXT NOT NULL,                       -- 'YYYY-MM-DD HH:MM:SS'
        started_by TEXT NOT NULL DEFAULT '',
        ended_at   TEXT NOT NULL DEFAULT '',
        ended_by   TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS login_attempts (
        ip TEXT NOT NULL,
        at INTEGER NOT NULL
    );
    SQL);
    // Columns added after the first release (CREATE TABLE IF NOT EXISTS doesn't add them to existing databases).
    add_column($pdo, 'admins', 'must_change_password', 'INTEGER NOT NULL DEFAULT 0');
    add_column($pdo, 'admins', 'starter_password', 'INTEGER NOT NULL DEFAULT 0');
    add_column($pdo, 'admins', 'member_id', 'INTEGER');
    add_column($pdo, 'admins', 'on_screen', 'INTEGER NOT NULL DEFAULT 1');
    add_column($pdo, 'admins', 'photo', 'BLOB');
    add_column($pdo, 'admins', 'photo_at', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'members', 'emergency_name', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'members', 'emergency_phone', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'members', 'emergency_note', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'members', 'source', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'members', 'address', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'signins', 'person_type', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'signins', 'extra_session_id', 'INTEGER');
    add_column($pdo, 'signins', 'signout_time', "TEXT NOT NULL DEFAULT ''");
    add_column($pdo, 'signins', 'signout_by', "TEXT NOT NULL DEFAULT ''");
    $pdo->exec('CREATE INDEX IF NOT EXISTS signins_open ON signins(signin_date, signout_time)');
    sync_setup($pdo);
}

function add_column(PDO $pdo, string $table, string $column, string $definition): void
{
    $cols = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    if (!in_array($column, $cols, true)) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
    }
}

function default_settings(): array
{
    return [
        'site_name'      => "Men's Shed Guernsey",
        'demo_mode'      => '0',
        'demo_session_id'=> '0',
        'reset_seconds'  => '15',
        'osk'            => '1',
        'any_time'       => '1',        // people can sign in and out outside session times too        // on-screen keyboard on the sign-in screen (and admin opened from it)
        'hs_title'       => 'Health and safety',
        'hs_text'        => "Before you start, please confirm that:\n\n"
            . "• I will only use tools and machines I have been shown how to use, or I will ask a volunteer first.\n"
            . "• I will wear the safety equipment provided (eye protection, ear defenders, dust masks) where needed.\n"
            . "• I will keep my work area tidy and report any damage, accident or near miss to a volunteer.\n"
            . "• I will not use machinery if I am unwell, tired, or have had alcohol or medication that could affect me.\n"
            . "• I know where the fire exits and the first aid kit are.\n"
            . "• I take part at my own risk and will follow any instructions from the volunteers on duty.",
        'hs_visitor_title' => 'Health and safety for visitors',
        'hs_visitor_text'  => "Welcome to the Shed. As a visitor, please confirm that:\n\n"
            . "• I will not use any machinery, power tools or hand tools unless a volunteer has said I may and is with me.\n"
            . "• I will stay out of marked work areas unless a volunteer is with me, and wear eye protection or ear defenders if asked.\n"
            . "• I know where the fire exits and the first aid kit are, and will follow the volunteers' instructions in an emergency.\n"
            . "• I will report any accident or near miss to a volunteer.\n"
            . "• I visit at my own risk and will sign out when I leave.",
        'membership_email' => '',       // membership secretary: told when someone changes their details at the screen
        'mail_mode'      => 'off',      // off | mail | smtp
        'mail_from'      => '',
        'mail_from_name' => "Men's Shed Guernsey",
        'smtp_host'      => '',
        'smtp_port'      => '587',
        'smtp_secure'    => 'tls',      // tls | ssl | none
        'smtp_user'      => '',
        'smtp_pass'      => '',
        'cron_key'       => '',         // secret for the web-cron address; made on first use
        'last_cron'      => '0',
    ];
}

function seed(PDO $pdo): void
{
    $pdo->beginTransaction();
    $set = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
    foreach (default_settings() as $k => $v) {
        $set->execute([$k, $v]);
    }

    // Two starter sessions.
    $s = $pdo->prepare('INSERT INTO sessions (name, weekday, start_time, end_time, food_enabled, report_enabled) VALUES (?, ?, ?, ?, ?, 1)');
    $s->execute(['Wednesday workshop', 3, '09:00', '14:00', 0]);
    $s->execute(['Saturday breakfast session', 6, '10:00', '14:00', 1]);
    $sat = (int)$pdo->lastInsertId();
    $f = $pdo->prepare('INSERT INTO food_options (session_id, name, sort_order) VALUES (?, ?, ?)');
    $f->execute([$sat, 'Bacon on toast', 1]);
    $f->execute([$sat, 'Bacon in bread', 2]);

    // Scheduled footfall reports (no recipients until admins add their email addresses).
    $r = $pdo->prepare('INSERT INTO scheduled_reports (name, frequency, send_day, send_time) VALUES (?, ?, ?, ?)');
    $r->execute(['Weekly footfall', 'weekly', 1, '08:00']);
    $r->execute(['Monthly footfall', 'monthly', 1, '08:00']);

    // Starter admin accounts with a simple shared password (see starter_admins()).
    $a = $pdo->prepare('INSERT OR IGNORE INTO admins (username, password_hash, created_at, starter_password) VALUES (?, ?, ?, 1)');
    foreach (starter_admins() as [$user, $hash]) {
        $a->execute([$user, $hash, date('Y-m-d H:i:s')]);
    }

    // Ten test people (to be replaced by the membership import).
    $m = $pdo->prepare('INSERT INTO members (first_name, last_name, postcode, email, member_type, notes, created_at,
                        emergency_name, emergency_phone, emergency_note, address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $now = date('Y-m-d H:i:s');
    foreach (test_visitors() as $t) {
        $m->execute([$t[0], $t[1], $t[2], $t[3], $t[4], 'Test person', $now, $t[5], $t[6], $t[7], $t[8] ?? '']);
    }
    $set->execute(['seeded', $now]);
    $pdo->commit();
}

function starter_admins(): array
{
    // All four share the simple password "shed2026" for trying the system out on the Shed's own network.
    // Change them (Admins page) before real membership data goes in.
    $hash = '$2y$10$PRBk7lRf2bQFPZT.5iJrbuvkaBlJ1L36qp1YIiqq9zdDvmqD6IX9C';
    return [['chair', $hash], ['secretary', $hash], ['treasurer', $hash], ['shedmanager', $hash]];
}

function test_visitors(): array
{
    // first, last, postcode, email, type, emergency contact name, phone, note, address (all made up)
    return [
        ['Dave',  'Le Page',   'GY1 2AB', 'dave.lepage@example.com',    'member',  'Sue Le Page (wife)', '07781 000101', ''],
        ['John',  'Ogier',     'GY5 7HQ', 'john.ogier@example.com',     'member',  'Mark Ogier (son)', '07781 000102', ''],
        ['John',  'Mahy',      'GY6 8LS', '',                           'member',  'Ann Mahy (wife)', '07781 000103', 'Diabetic: sweets in his jacket pocket'],
        ['Peter', 'Brehaut',   'GY2 4DX', 'peter.brehaut@example.com',  'member',  'Jill Brehaut (daughter)', '07781 000104', ''],
        ['Mike',  'Robin',     'GY4 6JN', '',                           'member',  '', '', ''],
        ['Steve', 'Tostevin',  'GY7 9QE', 'steve.tostevin@example.com', 'volunteer', 'Karen Tostevin (wife)', '07781 000106', ''],
        ['Paul',  'Le Prevost','GY3 5BU', '',                           'member',  'Linda Le Prevost (wife)', '07781 000107', 'Heart condition: GTN spray in his bag'],
        ['Tony',  'De Garis',  'GY8 0AL', 'tony.degaris@example.com',   'member',  'Rob De Garis (brother)', '07781 000108', ''],
        ['Colin', 'Bichard',   'GY9 3TW', '',                           'visitor', '', '', '', '3 Les Bas Courtils, St Sampson'],
        ['Alan',  'Falla',     'GY1 1WG', 'alan.falla@example.com',     'visitor', 'Jean Falla (wife)', '07781 000110', '', '12 Rue du Pré, St Peter Port'],
    ];
}

/** How a person type is shown. */
function type_label(string $type): string
{
    return ['member' => 'Member', 'volunteer' => 'Volunteer', 'visitor' => 'Visitor'][$type] ?? ($type === '' ? '–' : ucfirst($type));
}

function setting(string $key, ?string $default = null): string
{
    static $cache = null;
    if ($cache === null || $key === '__reload') {
        $cache = [];
        foreach (db()->query('SELECT key, value FROM settings') as $r) {
            $cache[$r['key']] = $r['value'];
        }
        if ($key === '__reload') {
            return '';
        }
    }
    return $cache[$key] ?? ($default ?? (default_settings()[$key] ?? ''));
}

function set_setting(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?)
                   ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute([$key, $value]);
    setting('__reload');
}
