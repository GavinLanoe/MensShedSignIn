<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
$site = setting('site_name');
header('Cache-Control: no-store');
if (is_copy()) {
    // The backup copy has no sign-in screen: people sign in at the Shed.
    $f = copy_freshness();
    ?><!DOCTYPE html>
<html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($site) ?>: backup copy</title><link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="stylesheet" href="assets/admin.css?v=5"></head>
<body><header class="bar"><span class="brand"><img src="assets/icon.svg" alt="" width="30" height="30"> <?= h($site) ?></span></header>
<main><h1>Backup copy</h1>
<p>This is a copy of the Shed's sign-in system, kept up to date from the PC at the Shed. People sign in and out on the screen at the Shed, not here.</p>
<p>Last in touch with the Shed PC: <b><?= $f['at'] ? h(date('D j M H:i', $f['at']) . ' (' . ago_text($f['ago']) . ')') : 'never' ?></b>.</p>
<p><a class="btn primary" href="admin/?p=here">See who is at the Shed</a> <span class="muted">(admins only: same username and password as at the Shed)</span></p>
</main></body></html>
<?php
    exit;
}
?><!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="theme-color" content="#1d3b2a">
<title><?= h($site) ?>: sign in</title>
<link rel="manifest" href="assets/manifest.json">
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/icon-180.png">
<link rel="stylesheet" href="assets/kiosk.css?v=5">
<link rel="stylesheet" href="assets/osk.css?v=1">
</head>
<body<?= setting('osk') !== '0' ? ' data-osk' : '' ?>>
<div id="demo-banner" class="demo-banner" hidden>Demo mode: try it out! Sign-ins made now are not counted.</div>

<header class="top">
  <div class="brand"><img src="assets/icon.svg" alt="" width="48" height="48"><span id="site-name"><?= h($site) ?></span></div>
  <div class="top-right">
    <div class="clock" id="clock"></div>
    <a class="admin-link" href="admin/?from=kiosk" aria-label="Admin (volunteers only)">
      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M12 2a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2h-1V7a5 5 0 0 0-5-5zm-3 8V7a3 3 0 0 1 6 0v3H9z"/></svg>
      Admin
    </a>
  </div>
</header>

<!-- Committee members who are signed in now (start and thank-you screens) -->
<div class="committee" id="committee" hidden>
  <p class="committee-label">Committee members<br>in the building</p>
  <ul class="committee-list" id="committee-list"></ul>
</div>

<main>
  <!-- Start: choose what to do -->
  <section class="screen" id="s-home" hidden>
    <h1>Welcome!</h1>
    <p class="lead" id="session-name"></p>
    <div class="home-buttons" id="home-open">
      <button class="home-btn member" type="button" data-mode="member"><b>Member</b><span>Sign in</span></button>
      <button class="home-btn visitor" type="button" data-mode="visitor"><b>Visitor</b><span>Sign in</span></button>
    </div>
    <div class="closed-box" id="home-closed" hidden>
      <h2>Sign-in is closed</h2>
      <p id="closed-next"></p>
      <p class="muted">If you need help, please ask a volunteer.</p>
    </div>
    <button class="home-btn out" type="button" data-mode="signout"><b>Sign out</b><span>when you leave</span></button>
    <p class="muted small center">Everyone in the building for 15 minutes or more should sign in, and sign out when they leave.</p>
  </section>

  <!-- Who are you? (sign in or sign out) -->
  <section class="screen" id="s-login" hidden>
    <h1 id="login-title">Sign in</h1>
    <p class="lead" id="login-lead"></p>
    <form id="f-login" autocomplete="off" novalidate>
      <label for="first">Your first name</label>
      <input id="first" name="first" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="40" required>
      <label for="pc" id="pc-label">Last 3 characters of your postcode</label>
      <input id="pc" name="pc" type="text" autocapitalize="characters" autocorrect="off" spellcheck="false" maxlength="4" class="pc" required>
      <p class="hint" id="pc-hint">For example, if your postcode is GY1 <b>2AB</b>, enter <b>2AB</b>.</p>
      <p class="error" id="login-error" role="alert"></p>
      <button class="big primary" type="submit" id="login-go">Sign in</button>
    </form>
    <button class="link" type="button" data-cancel>Back</button>
  </section>

  <!-- Returning visitor: check the details we have -->
  <section class="screen" id="s-vcheck" hidden>
    <h1>Welcome back, <span class="who"></span>!</h1>
    <p class="lead">Please check your details are still correct.</p>
    <dl class="details" id="vcheck-list"></dl>
    <button class="big primary" type="button" id="vcheck-yes">Yes, these are correct</button>
    <button class="big" type="button" id="vcheck-change">Change my details</button>
    <button class="link" type="button" data-cancel>Start again</button>
  </section>

  <!-- Visitor details: new visitors fill them in; returning visitors can correct them -->
  <section class="screen" id="s-vform" hidden>
    <h1 id="vform-title">Welcome! Please tell us about yourself</h1>
    <p class="lead" id="vform-lead">We keep these details so that next time you only need to check them.</p>
    <form id="f-vform" autocomplete="off" novalidate>
      <div class="pair">
        <div><label for="v-first">First name</label>
        <input id="v-first" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="40"></div>
        <div><label for="v-last">Surname</label>
        <input id="v-last" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="60"></div>
      </div>
      <label for="v-email">Email address <span class="opt">(if you have one)</span></label>
      <input id="v-email" type="email" autocapitalize="off" autocorrect="off" spellcheck="false" maxlength="120">
      <label for="v-address">Address <span class="opt">(house and road, parish)</span></label>
      <input id="v-address" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="200">
      <label for="v-postcode">Postcode</label>
      <input id="v-postcode" type="text" autocapitalize="characters" autocorrect="off" spellcheck="false" maxlength="10" class="pc">
      <h2 class="sub">In an emergency, who should we contact?</h2>
      <div class="pair">
        <div><label for="v-ename">Their name</label>
        <input id="v-ename" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="80"></div>
        <div><label for="v-ephone">Their phone number</label>
        <input id="v-ephone" type="text" autocorrect="off" spellcheck="false" maxlength="30" class="phone" data-osk-phone></div>
      </div>
      <p class="error" id="vform-error" role="alert"></p>
      <button class="big primary" type="submit">Next</button>
    </form>
    <button class="link" type="button" data-cancel>Start again</button>
  </section>

  <!-- Change emergency contact (from the health and safety screen) -->
  <section class="screen" id="s-contact" hidden>
    <h1>Your emergency contact</h1>
    <p class="lead">Who should we contact if something happens to you while you are here?</p>
    <form id="f-contact" autocomplete="off" novalidate>
      <label for="c-name">Their name <span class="opt">(and how they know you, e.g. wife, son)</span></label>
      <input id="c-name" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="80">
      <label for="c-phone">Their phone number</label>
      <input id="c-phone" type="text" autocorrect="off" spellcheck="false" maxlength="30" class="phone" data-osk-phone>
      <p class="error" id="contact-error" role="alert"></p>
      <button class="big primary" type="submit">Save</button>
    </form>
    <button class="link" type="button" id="contact-back">Back without changing</button>
  </section>

  <!-- Step 2: food -->
  <section class="screen" id="s-food" hidden>
    <h1>Hello <span class="who"></span>! What would you like to eat?</h1>
    <div class="choices" id="food-choices"></div>
    <button class="link" type="button" data-cancel>Start again</button>
  </section>

  <!-- Step 3: health and safety -->
  <section class="screen" id="s-hs" hidden>
    <h1><span id="hs-title">Health and safety</span></h1>
    <div class="contact-box" id="contact-box" hidden>
      <div><span class="muted">Your emergency contact</span><br><b id="contact-show"></b></div>
      <button class="change" type="button" id="contact-edit">Change</button>
      <p>Please check this is correct.</p>
    </div>
    <p class="lead">Hello <span class="who"></span>. Please read this and tick the box.</p>
    <div class="hs-text" id="hs-text" tabindex="0"></div>
    <label class="check"><input type="checkbox" id="agree"> <span>I have read this and I agree</span></label>
    <div id="email-block" hidden>
      <label class="check"><input type="checkbox" id="want-email"> <span id="email-label">Email me a confirmation</span></label>
    </div>
    <p class="error" id="hs-error" role="alert"></p>
    <button class="big primary" type="button" id="confirm">Confirm and sign in</button>
    <button class="link" type="button" data-cancel>Start again</button>
  </section>

  <!-- Done -->
  <section class="screen done" id="s-done" hidden>
    <div class="tick" aria-hidden="true">✓</div>
    <h1 id="done-title"></h1>
    <p class="lead" id="done-detail"></p>
    <p class="remind" id="done-remind">Please remember to <b>sign out</b> on this screen when you leave.</p>
    <p class="muted" id="done-email"></p>
    <button class="big" type="button" data-cancel>Done</button>
    <p class="muted small" id="done-count"></p>
  </section>
</main>

<script src="assets/osk.js?v=3"></script>
<script src="assets/kiosk.js?v=5"></script>
</body>
</html>
