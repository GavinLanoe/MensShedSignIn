# Notes for Claude Code: Men's Shed Guernsey sign-in

Sign-in system for the Men's Shed Guernsey lobby. Owner: Gavin. Repository: GavinLanoe/MensShedSignIn (first built in the GuernesiaisTranslator repository).
Plain British English in anything the site shows; readers are not technical.

- PHP 8.1+ and SQLite (one file, `data/signin.sqlite`). No framework, no build step. Web root is `public/`.
- Tables and starter data (10 test visitors, Wednesday and Saturday sessions, weekly/monthly reports) are in `lib/db.php`.
  New columns on an existing install need an `ALTER TABLE` in `migrate()`; `CREATE TABLE IF NOT EXISTS` won't add them.
- Demo sign-ins (`signins.demo = 1`) must never count in reports.
- Reports are sent once per session/period (`report_log` unique key). `run_due_reports()` is safe to call any time.
- Test: `ADMIN_PASSWORD=testpassword123 node tests/e2e.js` (uses its own temporary database via `SHED_DB_PATH`).
- Starter admins (chair, secretary, treasurer, shedmanager) are seeded in `lib/db.php` with the simple shared password `shed2026` (owner's choice: the site is only on the Shed's network) and `starter_password = 1`; the Admins page nags until they're changed.
- Don't commit `config.php` or anything in `data/`, `logs/` or `backups/`.
- The Shed PC updates itself nightly from `main` (`tools/update.php`, rolls back if checks fail). Only merge tested work to `main`.
  `tools/update.php` itself must keep working: a broken updater can't fix itself.

## Open questions

- Import of the membership database (CSV import exists on Visitors → Import; check the columns match their export).
- Health and safety wording is a placeholder: the Shed should supply the real text.
