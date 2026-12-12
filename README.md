# Men's Shed Guernsey: sign-in

A sign-in screen for a touch screen, tablet or PC at the Shed entrance, with an admin back office for managing members and visitors, sessions, food choices, who is in the building, and footfall reports.

## What it does

**Sign-in screen** (the web address of the site, e.g. `http://shed-pc/`)

The start screen has three big buttons: **Member**, **Visitor** and **Sign out**. Everyone in the building for 15 minutes or more should sign in, and sign out when they leave.

*Members* (and volunteers)
1. Enter their **first name** and the **last 3 characters of their postcode** (GY1 **2AB** → `2AB`).
2. If the session offers food, they pick from that session's food list (or "No food for me today, thanks").
3. The **health and safety statement** shows with their **emergency contact**, and they are asked to check it. **Change** lets them correct it; the change is saved and the **membership secretary is emailed** the old and new details.
4. They tick to agree. If they have an email address on file they can ask for a **confirmation email** (people without one aren't offered it).

*Visitors*
1. Enter their **first name** and their **full postcode**.
2. **Returning visitors** see the details we hold (name, email, address, postcode, emergency contact) and confirm them or press **Change my details**. Changes are saved and emailed to the membership secretary.
3. **New visitors** fill in their name, email address (optional), address, postcode and an emergency contact (required). These are kept for next time.
4. Food (if offered), then the **visitors' health and safety notice** (separate from the members' one, as visitors may not be allowed to use machinery), which they must agree to.

*After signing in*, a confirmation shows for **15 seconds**, reminding them to sign out when they leave, then the screen returns to the start.

*Sign out*: first name and the last 3 characters of the postcode. Signing out works even when sign-in is closed.

*Committee members in the building*: while a committee member is signed in, a bar under the title shows their first name and photo on the start screen and the thank-you screen, so people signing in can see who is in charge. They leave the bar when they sign out. Each admin is linked to their own record in People on the **Admins** page, where their photo is added (optional; without one, the first letter of their name is shown) and where they can be left off the screen.

- **Session times.** Scheduled sessions (for example Saturday 10:00–14:00 with bacon on toast or bacon in bread; Wednesday 09:00–14:00 with no food) decide what people are signed in to and whether food is offered. An admin can start an **extra session** for an evening or other unusual opening, and end it when done. By default people can also sign in **at any time**: outside sessions they are recorded as "Outside session times" (this can be switched off in Settings, which makes the screen say it is closed).
- Signing in again while still signed in just says "You are already signed in". After signing out, someone can sign in again (they are only counted once for that session in the reports).
- If someone walks away part-way through, the screen goes back to the start after 90 seconds.
- **On-screen keyboard**: tapping any text box brings up a large keyboard at the bottom of the screen. The Enter key says what it will do ("Next", "Sign in"). Names get a capital letter automatically, postcodes come out in capitals, phone boxes get a number pad and email boxes have `@` and `.com` keys. Admin pages opened from the sign-in screen's Admin button get the keyboard too. It can be switched off in Settings, for example on an iPad, which has a good keyboard of its own.
- **Demo mode** keeps the screen open all the time so people can try it. Demo sign-ins are kept apart and never counted in reports.

**Admin back office** (`/admin/`, password protected)

| Page | What it's for |
|---|---|
| Today | Is sign-in open now, how many are in the building, who has signed in today (and out), food totals. Sign someone in by hand. Start or end an extra session. |
| Who's here | **Everyone signed in and not yet signed out**, marked Member or Visitor, with an **Emergency contact** button for each (name, phone, any medical note) and **Show all emergency contacts** for a roll call. Print the list, sign someone out, or sign everyone out at the end of the day. |
| People | Members, volunteers and visitors: add, edit (including address and emergency contact), switch off or remove. Visitors who added themselves at the screen are marked. Import a spreadsheet (CSV). |
| Sessions & food | Opening days and times, whether food is offered, the food list, and the after-session email report. |
| Sign-in log | Every sign-in and sign-out by date, Member or Visitor, with CSV download. Delete mistakes and demo sign-ins. |
| Reports | Footfall by **day, week or month** for any date range: visits, different people (members and visitors), sessions held, average per session, first visits, by session, food, most regular. Chart, tables and CSV. |
| Reports → Email reports | **After-session reports** and **scheduled weekly/monthly reports**, each sent to a chosen list of admins (plus any other addresses). Preview, send now, and a log of what was sent. |
| Settings | Demo mode, signing in at any time, the two health and safety statements (members and visitors), the membership secretary's email address, the screen name, email (SMTP) settings with a test button. |
| Admins | Add/remove admins, their email addresses for reports, change your password. Link each admin to their People record and add a photo for the committee bar on the lobby screen. |

### Email reports

- **After each session**: when a session's sign-in closes, a summary goes to that session's recipients: how many signed in, first-ever visits, comparison with the last four sessions, food totals and who came (with times).
- **Weekly / monthly**: on the chosen day and time, a report of the last full week (Monday to Sunday) or last full month: visits and different people (with % change on the period before), sessions held, average per session, first visits, by session, by day/week, food, and optionally who came.
- Each report is only ever sent once per session/period. Admins receive reports if they have an email address on the Admins page and are ticked on the report.
- Reports need a timer on the server (see below). As a back-up, the sign-in screen also triggers the check every few minutes while it's switched on.

## Test people

Ten made-up people are added on first start (to be replaced when the membership list is imported):

| Member sign in | | Member sign in | |
|---|---|---|---|
| Dave / 2AB | email, emergency contact | Steve / 9QE | volunteer, email |
| John / 7HQ | email, emergency contact | Paul / 5BU | emergency contact with a medical note |
| John / 8LS | emergency contact with a medical note | Tony / 0AL | email |
| Peter / 4DX | email | Mike / 6JN | no email, no emergency contact |

| Visitor sign in | |
|---|---|
| Alan / GY1 1WG | returning visitor with email, address and emergency contact |
| Colin / GY9 3TW | returning visitor with no emergency contact (he'll be asked for one) |

The emails are `@example.com` addresses, so nothing reaches a real person. Remove them on the People page when you go live (their sign-ins can be deleted from the Sign-in log).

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

## Second copy at another site

A second copy of the system can run on another computer, for example a web server at a volunteer's home. The two copies are kept in step, so **the details are in two places**, and **if there is a fire, the list of who is at the Shed (with emergency contacts) can be seen from elsewhere**.

- **Both copies can be used.** Changes made on either (signing someone out, adding a person, a new committee photo, settings) reach the other within a few seconds.
- **If the same thing is changed on both at about the same time, the most recent change wins** on both computers. New people and sign-ins added on both at once never clash: the Shed PC numbers new rows with odd numbers and the second copy with even ones.
- **Each works on its own.** If the internet or the other computer is down, both carry on. Changes wait and are swapped when they can reach each other again.
- **The Shed PC starts every exchange** (a scheduled task, separate from the web server, so the sign-in screen never waits for it). It sends its changes and gets the second copy's changes back in the same message, at least every 15 seconds. The second copy never has to reach into the Shed's network. Once a day (and the first time) they swap everything, to settle anything that was missed.
- **Every admin page warns in red when the two have not been in touch for over 10 minutes** (for example because the Shed has lost power). On the second copy, **Who's here** always says when the Shed PC was last in touch. In a fire, that is the list as it was at that time.
- **Everything is copied**: people, emergency contacts, sign-ins, sessions, settings, admin accounts (and their passwords) and committee photos. Each message is signed with a secret key that both computers share, both ways, so nobody else can send or fake changes; old messages sent again are ignored.
- Email reports are only ever sent by the Shed PC.
- **Accounts that still have the shared starter password only work from the Shed's network (or Tailscale or the home network)**, never from the internet. Everyone who will use the second copy must choose their own password first.

### Setting it up

1. **Make a key** (on either computer): `php tools/sync.php --new-key`. Keep it secret.
2. **On the home server**: install the system as described under "Putting it on a web server" (PHP 8.1+ with `pdo_sqlite`; document root at `public/`). Create `config.php` with:
   ```php
   <?php
   return [
       'sync_key' => 'THE KEY',
   ];
   ```
   Don't create an admin account: they arrive from the Shed. Add the nightly update to cron (`15 3 * * * php /path/to/tools/update.php`). It doesn't need the reports cron job.
   Once the copies are linked, open the home server's admin **Settings** page from your home network and set **Who can reach this site** (your reverse proxy, Guernsey only) and untick "Also on this computer's local network" under **Where the sign-in screen can be used**: see below.
3. **On the Shed PC**: add to `config.php`:
   ```php
   'sync_url' => 'https://signin.example.org/sync.php',   // or http://home-server.your-tailnet.ts.net/sync.php over Tailscale
   'sync_key' => 'THE KEY',
   ```
   Then run `windows\install-tasks.ps1` again (as administrator) to add the task that keeps the copies in step. It runs `tools\sync.php --loop 290` every 5 minutes, which checks for changes every 5 seconds.
4. **Check it**: `php tools\sync.php` swaps changes straight away and says what happened; `php tools\sync.php --status` (on either computer) shows when they were last in touch. The **Settings** page on both has a **Second copy at another site** section; on the Shed PC it has a **Swap changes now** button.
5. Open the home server's address and sign in to the admin pages with a Shed admin account (one with its own password, if you are not on the home network).

The two computers' clocks must be right (within 10 minutes of each other, and "most recent change wins" relies on them: Windows and Linux set their clocks automatically). Keep both on the same version. They both update from GitHub every night; if one is a version behind, it skips anything it doesn't have room for yet and catches up at the next full swap after its update.

### Who can reach it

All of this is set on the admin **Settings** page.

**The sign-in screen only works at the Shed** (**Where the sign-in screen can be used**). On every copy it works on the computer itself, and on its local network unless "Also on this computer's local network" is unticked (a setting for each computer: untick it on a server at home). Add the Shed's **No-IP name** to the list (for example `mensshed.ddns.net`): it is looked up every few minutes, so it keeps working when the fibre's address changes. The list is shared by both copies, so if the Shed PC ever fails, the tablet at the Shed can use the second copy's sign-in screen instead. Anyone else sees "Sign in at the Shed" (the admin pages still work). On a computer with no second copy and an empty list, the screen works from anywhere, as before.

**Only from Guernsey** (**Who can reach this site**, a setting for each computer). Tick Guernsey (or other countries) and the whole site answers only internet addresses there, plus the computer itself, local networks, Tailscale and the Shed addresses. Everyone else gets "This site can only be used from Guernsey". The list of addresses comes from the free **DB-IP** country list (IP Geolocation by [DB-IP](https://db-ip.com), CC BY 4.0). It is downloaded when you save, kept in `data/geo.json`, and refreshed by itself each month (or with **Download the latest list now**, or `php tools/geo_update.php`). If the list is missing, outside addresses are refused (local networks still work). Country lists are good but not perfect: if someone in Guernsey is turned away, add their address to the Shed addresses or tick Jersey or the United Kingdom as well. `sync.php` is left out of the country check, as it only accepts messages signed with the key.

The page won't save a change that would turn away your own address. If you lock yourself out anyway, on the server: `php tools/access.php --countries off` (or `--show`, `--check 1.2.3.4`, `--trust-proxy 127.0.0.1`). Values in `config.php` (`trusted_proxies`, `geo_countries`, `kiosk_allow_local`) are used until the Settings page has been saved.

**Behind a reverse proxy** (nginx, Caddy, Apache…), add the proxy's address as this server sees it (often 127.0.0.1) under **Reverse proxy** on the Settings page, so the visitor's own address is used. If the admin pages are reached through a proxy that isn't listed yet, they say so, with a button to add it. Until then the sign-in screen and the country check turn everyone away through it, rather than taking every visitor for the server itself. The proxy must pass the visitor's address on, for example in nginx:
```nginx
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header Host $host;
```
(Caddy does this by itself.) Use https on the proxy: the Shed PC refuses to send over plain http except to local network or Tailscale addresses.

## Privacy notes

- The screen never shows anything about a person until they've entered their own first name and postcode ending, and even then only their first name and a masked email (d••••@example.com).
- Removing a person keeps their past sign-ins (with their name) so footfall figures stay correct; delete individual sign-ins from the Sign-in log if needed.
- Sign-in records hold names, so treat CSV downloads and report emails as personal data.

## Testing

```bash
ADMIN_PASSWORD=testpassword123 node tests/e2e.js
node tests/sync_test.js
```

`node tests/sync_test.js` tests the second copy: a Shed PC and a second copy (behind a pretend reverse proxy) side by side, changes both ways, most recent change wins, deletions, photos, wrong keys, forged and replayed messages, a second copy rebuilt from scratch, the out-of-touch warning, the sign-in screen only at the Shed, the Guernsey-only restriction and its Settings page (including not being able to lock yourself out).

`node tests/e2e.js` runs a temporary copy of the site with its own database and a pretend mail server, then walks through the sign-in screen in a browser (food, health and safety, emails, closed hours, demo mode) and the admin pages (adding people, CSV import, reports, after-session and weekly email reports). Needs Node.js with Playwright and Chromium.

## Files

- `public/index.php`, `public/assets/kiosk.*`: the sign-in screen. `public/api.php`: what the screen talks to.
- `public/admin/index.php`, `lib/admin_pages.php`, `lib/reports.php`: the back office and reports.
- `lib/db.php`: database tables, starter data and default settings. `lib/sessions.php`: opening times. `lib/mail.php`: email.
- `public/cron.php`, `tools/cron.php`: send due reports. `tools/create_admin.php`: make or reset an admin from the command line.
- `lib/sync.php`, `public/sync.php`, `tools/sync.php`: the second copy at another site.
- `lib/access.php`, `tools/access.php`, `tools/geo_update.php`: who may reach the site (sign-in screen only at the Shed, countries, reverse proxies).
- `tools/backup.php`: safe database backup. `tools/update.php`: update from GitHub with automatic roll-back.
- `windows/install-tasks.ps1`: registers the Windows scheduled tasks.
