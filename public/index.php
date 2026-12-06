<?php
declare(strict_types=1);
require dirname(__DIR__) . '/lib/bootstrap.php';
$site = setting('site_name');
header('Cache-Control: no-store');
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
<link rel="stylesheet" href="assets/kiosk.css?v=3">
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
      <label for="pc">Last 3 characters of your postcode</label>
      <input id="pc" name="pc" type="text" autocapitalize="characters" autocorrect="off" spellcheck="false" maxlength="4" class="pc" required>
      <p class="hint">For example, if your postcode is GY1 <b>2AB</b>, enter <b>2AB</b>.</p>
      <p class="error" id="login-error" role="alert"></p>
      <button class="big primary" type="submit" id="login-go">Sign in</button>
    </form>
    <button class="link" type="button" data-cancel>Back</button>
  </section>

  <!-- A visitor who isn't on the list yet -->
  <section class="screen" id="s-new" hidden>
    <h1>Welcome, <span class="who"></span>!</h1>
    <p class="lead">You haven't visited before (or not with those details), so we need a little more information.</p>
    <form id="f-new" autocomplete="off" novalidate>
      <label for="last">Your surname</label>
      <input id="last" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="60" required>
      <label for="ename">Who should we contact in an emergency? <span class="opt">(optional)</span></label>
      <input id="ename" type="text" autocapitalize="words" autocorrect="off" spellcheck="false" maxlength="80" placeholder="Their name">
      <label for="ephone">Their phone number <span class="opt">(optional)</span></label>
      <input id="ephone" type="text" autocorrect="off" spellcheck="false" maxlength="30" class="phone" data-osk-phone>
      <p class="error" id="new-error" role="alert"></p>
      <button class="big primary" type="submit">Next</button>
    </form>
    <button class="link" type="button" data-cancel>Start again</button>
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
    <p class="muted" id="done-email"></p>
    <button class="big" type="button" data-cancel>Done</button>
    <p class="muted small" id="done-count"></p>
  </section>
</main>

<script src="assets/osk.js?v=2"></script>
<script src="assets/kiosk.js?v=3"></script>
</body>
</html>
