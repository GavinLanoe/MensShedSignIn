# Writes the committee overview page. Called by build.js:  python3 committee.py emails.json out/committee/index.html
import json, html, sys
j = json.load(open(sys.argv[1]))
e = lambda s: html.escape(s, quote=True)
shots = [
 ("today", "Today", "Whether sign-in is open, how many are in the building, who has signed in and out today, food totals, signing someone in by hand, and starting or ending an extra session."),
 ("whos-here", "Who's here", "Everyone signed in and not yet signed out, marked Member or Visitor. Each has an Emergency contact button (here all are shown, as for a roll call). Print the list, or sign people out."),
 ("people", "People", "Members, volunteers and visitors, with their visits and whether an emergency contact is recorded. Visitors who added themselves at the screen are marked. Import the membership list from a spreadsheet."),
 ("person", "A person's record", "Name, address, postcode, email, phone, member or visitor, and the emergency contact with a note for first aiders."),
 ("session", "Sessions and food", "Opening days and times, whether food is offered and the food choices, and who gets the report when the session closes."),
 ("reports", "Footfall reports", "Visits, different people (members and visitors), sessions held and first visits, by week, month or day, for any dates. Download as a spreadsheet."),
 ("admins", "Committee on the screen", "On the Admins page each committee member is linked to their own record and can have a photo. While they are signed in, their first name and photo show in a bar on the lobby screen, so people know who is in charge."),
 ("settings", "Settings", "Demo mode, signing in at any time, the two health and safety statements, the membership secretary's email, the on-screen keyboard and the email set-up."),
]
slides = "".join(f'''
      <figure class="slide" id="shot-{k}">
        <a href="shots/{k}.jpg"><img src="shots/{k}.jpg" alt="Screenshot of the {e(t)} page" loading="lazy"></a>
        <figcaption><b>{e(t)}</b> {e(c)}</figcaption>
      </figure>''' for k, t, c in shots)
dots = "".join(f'<button type="button" data-go="shot-{k}">{e(t)}</button>' for k, t, c in shots)
page = f'''<!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Shed sign-in for the committee</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Archivo:wght@500;700;800&family=Source+Sans+3:wght@400;600&display=swap">
<style>
/* VOICE: plain, friendly and practical: a proposal for a volunteer committee
   IDEA: the noticeboard by the Shed door, with the real sign-in tablet pinned in the middle
   PICTURE: a working tablet (the live sign-in screen) in a wall-mounted frame
   COLOUR and TYPE: workshop green, warm paper, amber safety accent; Archivo headings, Source Sans body
   LAYOUT: green title band, tablet, then steps, screenshots, sample emails, set-up, decisions */
:root{{color-scheme:light dark;
  --bg:light-dark(#f4f0e6,#141a16);--card:light-dark(#fffdf8,#1d2520);--ink:light-dark(#1d211e,#e9ece6);--muted:light-dark(#5b605a,#a6ada4);
  --green:light-dark(#1d3b2a,#14271c);--green2:light-dark(#2f6b45,#5fae7c);--amber:#e8a33d;--line:light-dark(#ddd5c4,#2d3830)}}
:root[data-theme=light]{{color-scheme:light}}:root[data-theme=dark]{{color-scheme:dark}}
*{{box-sizing:border-box;min-width:0}}
body{{margin:0;background:var(--bg);color:var(--ink);font:17px/1.55 "Source Sans 3",system-ui,sans-serif;overflow-x:clip}}
h1,h2,h3{{font-family:Archivo,system-ui,sans-serif;line-height:1.08;text-wrap:balance;margin:0 0 .4em}}
h1{{font-size:clamp(34px,5vw,52px);font-weight:800}}h2{{font-size:clamp(26px,3.2vw,34px);font-weight:700}}h3{{font-size:19px;font-weight:700}}
p{{margin:0 0 .8em;max-width:68ch}}a{{color:var(--green2)}}
.band{{padding:clamp(28px,4vw,64px) max(5vw,16px)}}.wrap{{max-width:1180px;margin:0 auto}}
.top{{background:#1d3b2a;color:#f4f0e6;padding-bottom:clamp(120px,16vw,220px)}}
.top p{{color:#cfe0d5;font-size:19px}}.top .tag{{display:inline-block;background:var(--amber);color:#2b1a00;font-weight:600;border-radius:6px;padding:2px 10px;font-size:15px;margin-bottom:14px}}
.kiosk{{margin-top:calc(-1 * clamp(110px,15vw,210px));padding-top:0}}
.frame{{background:#2a2d2b;border-radius:28px;padding:clamp(10px,1.6vw,20px);box-shadow:0 24px 60px rgba(0,0,0,.28),inset 0 0 0 2px #3c403d;max-width:1000px;margin:0 auto}}
.frame iframe{{display:block;width:100%;aspect-ratio:4/3;border:0;border-radius:12px;background:#f7f4ee}}
.try{{max-width:1000px;margin:16px auto 0;display:flex;flex-wrap:wrap;gap:8px 18px;color:var(--muted);font-size:16px}}
.try b{{color:var(--ink)}}
.steps{{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px;margin-top:20px}}
.step{{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:18px}}
.step .n{{display:inline-grid;place-items:center;width:34px;height:34px;border-radius:50%;background:var(--green2);color:#fff;font:700 17px Archivo,sans-serif;margin-bottom:10px}}
.step p{{margin:0;color:var(--muted)}}
.facts{{display:flex;flex-wrap:wrap;gap:8px 26px;margin-top:22px;color:var(--muted)}}.facts span::before{{content:"✓ ";color:var(--green2);font-weight:700}}
.tabs{{display:flex;flex-wrap:wrap;gap:8px;margin:14px 0}}
.tabs button,.nav button{{font:600 15px "Source Sans 3",sans-serif;min-height:44px;padding:8px 14px;border-radius:10px;border:2px solid var(--green2);background:transparent;color:var(--green2);cursor:pointer}}
.tabs button.on{{background:var(--green2);color:#fff}}
button:focus-visible,a:focus-visible{{outline:3px solid var(--amber);outline-offset:2px}}
.reel{{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;gap:18px;scrollbar-width:thin;padding-bottom:6px}}
.slide{{flex:0 0 100%;scroll-snap-align:start;margin:0;background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}}
.slide img{{display:block;width:100%;height:clamp(260px,52vw,620px);object-fit:cover;object-position:top left;border-bottom:1px solid var(--line)}}
.slide figcaption{{padding:14px 18px;color:var(--muted)}}.slide figcaption b{{color:var(--ink);margin-right:6px}}
.nav{{display:flex;gap:8px;justify-content:flex-end;margin-top:10px}}
.mails{{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;margin-top:18px}}
.mail{{background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden;display:flex;flex-direction:column}}
.mail header{{padding:12px 16px;border-bottom:1px solid var(--line);font-size:15px;color:var(--muted)}}.mail header b{{color:var(--ink);display:block;font-size:16px}}
.mail pre{{margin:0;padding:14px 16px;font:14px/1.5 ui-monospace,Consolas,monospace;white-space:pre-wrap;max-height:430px;overflow:auto}}
.cols{{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:30px;margin-top:10px}}
ul.plain{{margin:0;padding-left:1.1em}}ul.plain li{{margin-bottom:.45em}}
.decide{{background:#1d3b2a;color:#f4f0e6}}.decide h2{{color:#fff}}.decide a{{color:#f3c879}}
.decide ol{{margin:14px 0 0;padding-left:1.3em;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 34px}}
.decide li{{padding-left:4px}}.decide li b{{color:#fff}}.decide li span{{color:#cfe0d5}}
footer{{padding:22px max(5vw,16px);color:var(--muted);font-size:15px}}
@media(max-width:860px){{.steps{{grid-template-columns:repeat(2,minmax(0,1fr))}}.mails,.cols,.decide ol{{grid-template-columns:minmax(0,1fr)}}}}
@media(max-width:600px){{.steps{{grid-template-columns:minmax(0,1fr)}}.frame iframe{{aspect-ratio:3/4}}.frame{{border-radius:18px}}}}
@media(prefers-reduced-motion:no-preference){{.reel{{scroll-behavior:smooth}}}}
.btn-open{{display:inline-block;background:#2f6b45;color:#fff;font-weight:700;padding:10px 18px;border-radius:10px;text-decoration:none;margin-right:8px}}
.who-h{{margin:22px 0 10px;color:var(--green2)}}
</style>
</head>
<body>
<section class="band top">
  <div class="wrap">
    <span class="tag">For the committee · pretend data throughout</span>
    <h1>Signing in at the Shed</h1>
    <p>A touch screen in the lobby where members and visitors sign in and out, check their emergency contact, choose breakfast when it's on, and agree to the health and safety rules. Volunteers can see at a glance who is in the building, and get the numbers without a paper register. Try it below.</p>
  </div>
</section>

<section class="band kiosk">
  <div class="frame"><iframe src="kiosk.html" title="The sign-in screen, working with pretend visitors"></iframe></div>
  <div class="try"><span>Try <b>Member</b> as <b>Dave</b> with <b>2AB</b>, or <b>Visitor</b> as <b>Alan</b> with <b>GY1 1WG</b> (or a new name and postcode).</span><span>Then <b>Sign out</b> with the same name and the last 3 of the postcode.</span><span>The buttons under the screen switch between session types; "People to try" lists more.</span><span>Volunteers use the Admin button, top right.</span></div>
</section>

<section class="band">
  <div class="wrap">
    <h2>How a visit works</h2>
    <h3 class="who-h">Members</h3>
    <div class="steps">
      <div class="step"><span class="n">1</span><h3>Sign in</h3><p>Press <b>Member</b>, then first name and the last 3 characters of their postcode, for example GY1 <b>2AB</b> → 2AB.</p></div>
      <div class="step"><span class="n">2</span><h3>Breakfast</h3><p>On Saturdays: bacon on toast, bacon in bread, or no food. The choices are set by the volunteers.</p></div>
      <div class="step"><span class="n">3</span><h3>Check and agree</h3><p>Their emergency contact is shown to check, with a <b>Change</b> button. They tick to agree to the health and safety statement.</p></div>
      <div class="step"><span class="n">4</span><h3>Done</h3><p>"Thank you, Dave." Shown for 15 seconds, with a reminder to sign out when they leave.</p></div>
    </div>
    <h3 class="who-h">Visitors</h3>
    <div class="steps">
      <div class="step"><span class="n">1</span><h3>Sign in</h3><p>Press <b>Visitor</b>, then first name and full postcode.</p></div>
      <div class="step"><span class="n">2</span><h3>Their details</h3><p>New visitors give name, email (if they have one), address, postcode and an emergency contact. Next time they just check them.</p></div>
      <div class="step"><span class="n">3</span><h3>Visitors' rules</h3><p>A separate health and safety notice for visitors, who may not be allowed to use the machinery.</p></div>
      <div class="step"><span class="n">4</span><h3>Sign out</h3><p>Everyone presses <b>Sign out</b> when they leave, with their first name and postcode ending.</p></div>
    </div>
    <div class="facts"><span>Committee members in the building shown on the screen, with their photo</span><span>Changed details are emailed to the membership secretary</span><span>Extra sessions started by a volunteer</span><span>Signing in at any time, if wanted</span><span>Email confirmation only for people with an email address</span><span>Demo mode for practice, not counted</span></div>
  </div>
</section>

<section class="band" style="padding-top:0" id="volunteers">
  <div class="wrap">
    <h2>What the volunteers see</h2>
    <p>The admin pages need a username and password. They can be opened from the Admin button on the lobby screen, which signs out by itself if left, or from a phone or laptop.</p>
    <p><a class="btn-open" href="admin/login.html" onclick="try{{sessionStorage.setItem('pvBack','index.html#volunteers')}}catch(e){{}}">Try the admin pages</a> They work like the real thing with pretend data (any username and password will do), but nothing you change is saved. Or press <b>Admin</b> on the lobby screen above.</p>
    <div class="tabs" id="tabs">{dots}</div>
    <div class="reel" id="reel">{slides}
    </div>
    <div class="nav"><button type="button" id="prev">← Previous</button><button type="button" id="next">Next →</button></div>
  </div>
</section>

<section class="band" style="padding-top:0">
  <div class="wrap">
    <h2>Reports arrive by email</h2>
    <p>When a session closes, a summary goes to the people chosen for it. Weekly and monthly reports compare with the period before. Both of these were produced by the system from the pretend data.</p>
    <div class="mails">
      <article class="mail"><header>After the Saturday session<b>{e(j['session'][0])}</b></header><pre>{e(j['session'][1])}</pre></article>
      <article class="mail"><header>Monthly report<b>{e(j['monthly'][0])}</b></header><pre>{e(j['monthly'][1])}</pre></article>
    </div>
  </div>
</section>

<section class="band" style="padding-top:0">
  <div class="wrap cols">
    <div>
      <h2>How it would run at the Shed</h2>
      <ul class="plain">
        <li>One Windows PC with a touch screen in the lobby runs everything. Nothing is stored on outside websites.</li>
        <li>The screen is locked to the sign-in page (Windows kiosk mode), with its own large keyboard.</li>
        <li>The database is backed up every night. Updates install themselves overnight, never during a session, and undo themselves if anything goes wrong.</li>
        <li>Volunteers can reach the admin pages from home through a private, encrypted link (Tailscale), without opening the Shed's internet to the public.</li>
        <li>A <b>second copy</b> runs on a computer away from the Shed, and the two are kept in step within seconds: changes can be made on either, and if the same thing is changed on both, the most recent change is kept. If there is a fire, Who's here and the emergency contacts can be opened there, with a note of when the Shed PC was last in touch. Each carries on working on its own if the link is down.</li>
        <li>The sign-in screen only works at the Shed (its internet address is followed through its No-IP name), and the second copy only answers internet addresses in Guernsey. Admin accounts with the shared starter password only work at the Shed.</li>
        <li>Emails are sent through the Shed's own email account.</li>
      </ul>
    </div>
    <div>
      <h2>Personal information</h2>
      <ul class="plain">
        <li>It keeps names, postcodes, emergency contacts and, optionally, email addresses; for visitors also their address. Plus the date, times and breakfast choice of each visit.</li>
        <li>Emergency contacts are only shown to admins, on the Who's here page, and to the person themselves when they sign in.</li>
        <li>A returning visitor's details are shown on the screen once their first name and full postcode have been typed, so they can check them.</li>
        <li>Report emails list who came, so they should only go to people who need them. This needs to fit the Shed's data protection policy.</li>
      </ul>
    </div>
  </div>
</section>

<section class="band decide">
  <div class="wrap">
    <h2>What we need the committee to decide</h2>
    <ol>
      <li><b>Health and safety wording.</b> <span>The statements for members and for visitors are placeholders and need the Shed's own text.</span></li>
      <li><b>Sessions and breakfast.</b> <span>Confirm the days, opening times and food choices.</span></li>
      <li><b>Who gets reports.</b> <span>After each session, weekly, monthly, and whether names are included.</span></li>
      <li><b>Admins.</b> <span>Which volunteers get an admin login, and a photo of each committee member for the screen (each person's choice).</span></li>
      <li><b>Privacy.</b> <span>A short notice for members, and how long visit records are kept.</span></li>
      <li><b>The PC.</b> <span>A touch-screen PC running Windows 10 or 11 <b>Pro</b>, needed for the locked kiosk mode.</span></li>
      <li><b>Membership list.</b> <span>Who provides it, as a spreadsheet, for importing.</span></li>
      <li><b>Membership secretary.</b> <span>The email address that is told when someone changes their details at the screen.</span></li>
      <li><b>In an emergency.</b> <span>Who looks at the Who's here list if the building is evacuated (at the PC, or on the second copy away from the Shed), and which committee members can open the second copy from their phones (each with their own password).</span></li>
    </ol>
  </div>
</section>
<footer>All names, postcodes, phone numbers and figures on this page are made up. The sign-in screen above is a working copy; nothing typed into it is saved or sent.</footer>

<script>
{{
const reel = document.getElementById('reel');
const tabs = [...document.querySelectorAll('#tabs button')];
const slides = [...reel.querySelectorAll('.slide')];
const go = (i) => {{ i = Math.max(0, Math.min(slides.length - 1, i)); slides[i].scrollIntoView({{ block: 'nearest', inline: 'start' }}); }};
const current = () => Math.round(reel.scrollLeft / Math.max(1, reel.clientWidth + 18));
const mark = () => {{ const c = current(); tabs.forEach((t, i) => t.classList.toggle('on', i === c)); }};
tabs.forEach((t, i) => t.addEventListener('click', () => go(i)));
document.getElementById('prev').addEventListener('click', () => go(current() - 1));
document.getElementById('next').addEventListener('click', () => go(current() + 1));
reel.addEventListener('scroll', () => requestAnimationFrame(mark), {{ passive: true }});
reel.tabIndex = 0;
reel.addEventListener('keydown', (ev) => {{ if (ev.key === 'ArrowRight') {{ go(current() + 1); ev.preventDefault(); }} if (ev.key === 'ArrowLeft') {{ go(current() - 1); ev.preventDefault(); }} }});
mark();
}}
</script>
</body>
</html>
'''
open(sys.argv[2], 'w').write(page)
