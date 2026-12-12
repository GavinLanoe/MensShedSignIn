# Notes for Claude Code: Men's Shed Guernsey sign-in

Sign-in system for the Men's Shed Guernsey lobby. Owner: Gavin. Repository: GavinLanoe/MensShedSignIn (first built in the GuernesiaisTranslator repository).
Plain British English in anything the site shows; readers are not technical.

- PHP 8.1+ and SQLite (one file, `data/signin.sqlite`). No framework, no build step. Web root is `public/`.
- Tables and starter data (10 test visitors, Wednesday and Saturday sessions, weekly/monthly reports) are in `lib/db.php`.
  New columns on an existing install need an `ALTER TABLE` in `migrate()`; `CREATE TABLE IF NOT EXISTS` won't add them.
- Demo sign-ins (`signins.demo = 1`) must never count in reports.
- Kiosk flow (public/api.php + assets/kiosk.js): members sign in with first name + last 3 of postcode and check their emergency
  contact on the health and safety screen; visitors use first name + full postcode, confirm (or enter) their details incl.
  emergency contact, and get the separate visitors' H&S text. Changes made at the screen are emailed to `membership_email`.
  Sign-out uses first name + last 3 of postcode. `kiosk_state()` picks scheduled session > extra session > "Outside session times" (setting `any_time`).
- Who's here = today's sign-ins with `signout_time = ''`. Emergency contact details are admin-only.
- Committee bar on the lobby screen: `committee_in()` = admins with `on_screen = 1` whose `member_id` person is in Who's here.
  Only first names and photos go to the screen. Photos are small square JPEGs in `admins.photo` (so backups include them),
  served by `api.php?action=photo` only for admins shown on the screen.
- Second copy (lib/sync.php), active-active: 'shed' mode = has sync_url (starts every exchange from `tools/sync.php --loop`, a Windows task,
  never the web server: it is single-threaded); 'second' = only sync_key (answers at public/sync.php; no seed, no reports); 'alone'.
  Triggers keep `sync_meta` (per-row ms time + node, tombstones) and `sync_log`; most recent change wins (ties: node id). Requests
  and answers are HMAC-signed. New rows in copied tables MUST use `insert_row()` (odd ids at the Shed, even on the second copy; the
  sync test checks this). New tables go in `sync_tables()`; per-computer settings in `SYNC_LOCAL_SETTINGS`. Test: `node tests/sync_test.js`.
- lib/access.php (all set on Settings; config.php values are fallbacks until saved): `client_ip()` (trusted_proxies +
  X-Forwarded-For; XFF from an unlisted private address = 'unknown'), `kiosk_allowed()` (loopback, LAN if kiosk_allow_local,
  shared setting kiosk_allow: IPs/CIDRs/No-IP names), `geo_guard()` in bootstrap (geo_countries, data/geo.json from DB-IP, refreshed
  monthly after a response; sync.php defines NO_GEO_GUARD). trusted_proxies, geo_countries, kiosk_allow_local are per-computer
  (SYNC_LOCAL_SETTINGS). Saving is tried on the current request first (ACCESS_TRY) so admins can't lock themselves out;
  recovery: `php tools/access.php`. Starter-password accounts can't log in from non-private addresses.
- Reports are sent once per session/period (`report_log` unique key). `run_due_reports()` is safe to call any time.
- Test: `ADMIN_PASSWORD=testpassword123 node tests/e2e.js` (uses its own temporary database via `SHED_DB_PATH`).
- Starter admins (chair, secretary, treasurer, shedmanager) are seeded in `lib/db.php` with the simple shared password `shed2026` (owner's choice: the site is only on the Shed's network) and `starter_password = 1`; the Admins page nags until they're changed.
- Don't commit `config.php` or anything in `data/`, `logs/` or `backups/`.
- The Shed PC updates itself nightly from `main` (`tools/update.php`, rolls back if checks fail). Only merge tested work to `main`.
  `tools/update.php` itself must keep working: a broken updater can't fix itself.

## Open questions

- Import of the membership database (CSV import exists on People → Import, including address and emergency contact columns; check they match their export).
- Health and safety wording (members' and visitors') is a placeholder: the Shed should supply the real text.
- Fire / evacuation: built as the second copy (lib/sync.php). Still to decide: who looks at it in an emergency.
- Data protection: the owner is handling the policy separately (the system now stores visitors' addresses and everyone's emergency contacts).
