# Men's Shed Guernsey: visitor sign-in

A sign-in screen for a tablet, iPad or PC at the Shed entrance, with an admin back office for managing visitors, sessions, food choices and footfall reports.

## What it does

**Sign-in screen** (the web address of the site, e.g. `https://signin.example.org/`)

1. The visitor enters their **first name** and the **last 3 characters of their postcode** (GY1 **2AB** → `2AB`).
2. If the session offers food, they pick from that session's food list (or "No food for me today, thanks").
3. They read the **health and safety statement** and tick to agree. They can also ask for a **confirmation email**: to the address on file, or one they type if none is on file.
4. A "Thank you" screen shows, then clears itself after 10 seconds for the next person.

- Sign-in only works **during a session's opening times** (for example Saturday 10:00–14:00 with bacon on toast or bacon in bread; Wednesday 09:00–14:00 with no food). Outside those times the screen says it's closed and shows when the next session is.
- Signing in twice in the same session just says "You are already signed in".
- If someone walks away part-way through, the screen goes back to the start after 90 seconds.
- **On-screen keyboard**: tapping any text box brings up a large keyboard at the bottom of the screen. The Enter key says what it will do ("Next", "Sign in"). Names get a capital letter automatically, postcodes come out in capitals, and email boxes have `@` and `.com` keys. Admin pages opened from the sign-in screen's Admin button get the keyboard too. It can be switched off in Settings, for example on an iPad, which has a good keyboard of its own.
- **Demo mode** keeps the screen open all the time so people can try it. Demo sign-ins are kept apart and never counted in reports.

**Admin back office** (`/admin/`, password protected)

| Page | What it's for |
|---|---|
| Today | Is sign-in open now, who has signed in today, food totals. Sign someone in by hand if the screen can't find them. |
| Visitors | Add, edit, switch off or remove people. Import a spreadsheet (CSV). Warns if two people would have the same name and postcode ending. |
| Sessions & food | Opening days and times, whether food is offered, the food list, and the after-session email report. |
| Sign-in log | Every sign-in by date, with CSV download. Delete mistakes and demo sign-ins. |
| Reports | Footfall by **day, week or month** for any date range: visits, different people, sessions held, average per session, first visits, by session, food, most regular. Chart, tables and CSV. |
| Reports → Email reports | **After-session reports** and **scheduled weekly/monthly reports**, each sent to a chosen list of admins (plus any other addresses). Preview, send now, and a log of what was sent. |
| Settings | Demo mode, the health and safety wording, the screen name, email (SMTP) settings with a test button. |
| Admins | Add/remove admins, their email addresses for reports, change your password. |

### Email reports

- **After each session**: when a session's sign-in closes, a summary goes to that session's recipients: how many signed in, first-ever visits, comparison with the last four sessions, food totals and who came (with times).
- **Weekly / monthly**: on the chosen day and time, a report of the last full week (Monday to Sunday) or last full month: visits and different people (with % change on the period before), sessions held, average per session, first visits, by session, by day/week, food, and optionally who came.
- Each report is only ever sent once per session/period. Admins receive reports if they have an email address on the Admins page and are ticked on the report.
- Reports need a timer on the server (see below). As a back-up, the sign-in screen also triggers the check every few minutes while it's switched on.

## Test visitors

Ten test visitors are added on first start (to be replaced when the membership list is imported):

| Sign in as | | Sign in as | |
|---|---|---|---|
| Dave / 2AB | email on file | Steve / 9QE | email on file |
| John / 7HQ | email on file | Paul / 5BU | |
| John / 8LS | | Tony / 0AL | email on file |
| Peter / 4DX | email on file | Colin / 3TW | |
| Mike / 6JN | | Alan / 1WG | email on file |

The emails are `@example.com` addresses, so nothing reaches a real person. Remove them on the Visitors page when you go live (their sign-ins can be deleted from the Sign-in log).

## Putting it on a web server

Needs **PHP 8.1 or newer** with the `pdo_sqlite` extension (standard on almost all hosting). No separate database server is needed: everything is kept in one file, `data/signin.sqlite`.

1. Upload the whole folder (a copy of this repository).
2. Point the website's **document root at the `public/` folder** (so `lib/`, `data/` and `tools/` can't be reached from the web). On shared hosting where you can't choose this, the `.htaccess` files in those folders block access on Apache.
3. Make sure the web server can write to `data/`.
4. Sign in at `/admin/` with one of the four **starter admin accounts**: `chair`, `secretary`, `treasurer` or `shedmanager`. All four use the simple password **`shed2026`**, so the committee can try the system on the touch screen. The site is only reachable on the Shed's own network. The Admins page lists the accounts still on this shared password. **Change them, or remove the ones you don't need, before real membership data goes in.** To reset a forgotten password on the PC: `php tools/create_admin.php USERNAME`.
5. In **Settings**, set up email (for Microsoft 365: `smtp.office365.com`, port 587, TLS; Gmail: `smtp.gmail.com`, port 587, TLS with an app password) and press **Send test**.
6. Set up a timer to send the reports every 10 minutes. Either:
   - cron: `*/10 * * * * php /path/to/MensShedSignIn/tools/cron.php`, or
   - a web-cron service calling the address shown on **Reports → Email reports** (it contains a secret key).
7. Use **HTTPS** (most hosts offer a free certificate).

To try it on your own computer: `php -S localhost:8080 -t public` in this folder, then open http://localhost:8080/ and http://localhost:8080/admin/.

**Back-ups**: `php tools/backup.php` makes a safe copy of the database (it holds everything) while the site is running. On the Shed PC this runs every night.

## Setting up the tablet at the entrance

**iPad**
1. Open the sign-in address in Safari, tap Share → **Add to Home Screen**. Open it from the home screen: it runs full screen with no address bar.
2. Turn on **Guided Access** (Settings → Accessibility → Guided Access) and start it with a triple-click of the side/home button. This locks the iPad to the sign-in screen.
3. Settings → Display & Brightness → Auto-Lock: **Never**. Keep it on charge.
4. Consider switching off the site's on-screen keyboard (admin → Settings) and using the iPad's own.

**Android tablet**: add to the home screen from Chrome, and use **Screen pinning** (Settings → Security) to lock it to the app.

**Windows PC**: use Edge or Chrome in kiosk mode (`msedge --kiosk https://your-address/ --edge-kiosk-type=fullscreen`) or Windows' Assigned Access.

**Admin button on the sign-in screen.** Volunteers can tap **Admin** (top right) to open the back office on the lobby screen. Because the screen is public:
- the admin login page goes back to the sign-in screen after 1 minute if nobody uses it;
- once signed in, the button reads **Sign out and return to sign-in screen**;
- if an admin walks away, a warning appears after about 1¾ minutes without a touch. After another 15 seconds they are signed out and the sign-in screen comes back. "Stay here" cancels it.

Admins using their own computer or phone (not via the lobby button) keep the normal one-hour sign-in.

## Automatic updates from GitHub

The Shed PC can update itself every night from the GitHub repository, so changes made there reach the screen without anyone visiting the PC.

**How it works** (`tools/update.php`, run nightly at 03:15 by a scheduled task):

1. It does nothing while a session is open or due to start within the hour.
2. It checks the `main` branch on GitHub. If nothing has changed, it stops.
3. It backs up the database, switches to the new version and restarts the web server.
4. It checks every PHP file, that the database opens, and that the sign-in screen answers properly.
5. If any check fails, it **puts the previous version back** automatically.
6. Admins with an email address get an email saying what changed, or what went wrong. The result also appears under **Settings → Software updates**.

The database and `config.php` are not in GitHub, so updates never touch them. Anything changed by hand in the code on the PC is replaced by the GitHub version (the email says so).

**Only put tested changes on `main`.** Make changes on another branch, try them (for example with `node tests/e2e.js`), then merge to `main`. The Shed picks them up that night.

### Setting it up on the Shed PC (once)

1. Install **Git for Windows** and **PHP**.
2. Give the PC read-only access to the repository with a **deploy key**. This is a key that can only read this one repository:
   - In PowerShell: `ssh-keygen -t ed25519 -N '""' -f C:\MensShed\keys\deploy_key`
   - On GitHub: repository → Settings → Deploy keys → Add deploy key. Paste in the contents of `deploy_key.pub`, and **leave "Allow write access" unticked**.
   - Make sure only administrators can read `C:\MensShed\keys`. SYSTEM always can.
3. Copy the repository onto the PC with that key, and set the folder to always use it:
   ```
   git -c core.sshCommand="ssh -i C:/MensShed/keys/deploy_key -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new" clone git@github.com:GavinLanoe/MensShedSignIn.git C:\MensShed\app
   cd C:\MensShed\app
   git config core.sshCommand "ssh -i C:/MensShed/keys/deploy_key -o IdentitiesOnly=yes -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=C:/MensShed/keys/known_hosts"
   ```
4. Create `config.php` (copy `config.example.php`) and add the command that restarts the web server service, for example:
   ```php
   'restart_command' => ['C:\\MensShed\\nssm.exe', 'restart', 'ShedSignin'],
   ```
5. In PowerShell run as administrator: `powershell -ExecutionPolicy Bypass -File windows\install-tasks.ps1 -PhpExe C:\php\php.exe`. This registers three scheduled tasks: email reports every 10 minutes, the nightly backup at 02:30, and the update at 03:15.
6. Test it: `php tools\update.php --check` says whether an update is waiting. `php tools\update.php --force` updates now, even during a session.

Logs are in the `logs` folder. Backups go to the `backups` folder (the newest 14 are kept). Set `backup_dir` in `config.php` to put them on a USB drive or in a OneDrive folder instead.

## Privacy notes

- The screen never shows anything about a person until they've entered their own first name and postcode ending, and even then only their first name and a masked email (d••••@example.com).
- Removing a person keeps their past sign-ins (with their name) so footfall figures stay correct; delete individual sign-ins from the Sign-in log if needed.
- Sign-in records hold names, so treat CSV downloads and report emails as personal data.

## Testing

```bash
ADMIN_PASSWORD=testpassword123 node tests/e2e.js
```

Runs a temporary copy of the site with its own database and a pretend mail server, then walks through the sign-in screen in a browser (food, health and safety, emails, closed hours, demo mode) and the admin pages (adding people, CSV import, reports, after-session and weekly email reports). Needs Node.js with Playwright and Chromium.

## Files

- `public/index.php`, `public/assets/kiosk.*`: the sign-in screen. `public/api.php`: what the screen talks to.
- `public/admin/index.php`, `lib/admin_pages.php`, `lib/reports.php`: the back office and reports.
- `lib/db.php`: database tables, starter data and default settings. `lib/sessions.php`: opening times. `lib/mail.php`: email.
- `public/cron.php`, `tools/cron.php`: send due reports. `tools/create_admin.php`: make or reset an admin from the command line.
- `tools/backup.php`: safe database backup. `tools/update.php`: update from GitHub with automatic roll-back.
- `windows/install-tasks.ps1`: registers the Windows scheduled tasks.
