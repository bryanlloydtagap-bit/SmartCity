<?php /** Customer authentication. Vars: $mode ('login'|'register'), $error. */ ?>
<?php $isLogin = ($mode ?? 'login') === 'login'; ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $isLogin ? 'Sign in' : 'Join the community' ?> · FarmConnect</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@500;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/customer/auth.css">
</head>
<body>
<div class="auth">

  <aside class="auth-side">
    <a class="brand" href="/"><span class="brand-mark">SF</span><span class="brand-name">FarmConnect<small>SUSTAINABLE FARM COMMUNITY</small></span></a>
    <div class="side-copy">
      <h2>Smarter farming,<br>one field at a time.</h2>
      <p>Browse vegetables, place orders or reservations, and receive farm availability updates.</p>
      <div class="feature"><i>~</i><div><b>Smart irrigation</b>Soil moisture drives automatic watering.</div></div>
      <div class="feature"><i>◉</i><div><b>Live farm conditions</b>Soil, greenhouse and water readings in real time.</div></div>
      <div class="feature"><i>⌂</i><div><b>Alerts that matter</b>Get notified the moment something needs attention.</div></div>
    </div>
    <div class="side-foot">LOCAL PROTOTYPE · SIMULATED SENSORS</div>
  </aside>

  <main class="auth-main">
    <div class="auth-card">
      <a class="brand mobile-brand" href="/"><span class="brand-mark">SF</span><span class="brand-name">FarmConnect<small>SUSTAINABLE FARM COMMUNITY</small></span></a>

      <div class="eyebrow">FARM COMMUNITY ACCESS</div>
      <h1><?= $isLogin ? 'Welcome back' : 'Join the community' ?></h1>
      <p class="lead"><?= $isLogin ? 'Sign in to access your farm monitoring workspace.' : 'Create a community account to follow farm updates and alerts.' ?></p>

      <?php if (! empty($error)): ?>
        <div class="alert" role="alert"><span>⚠</span><span><?= esc($error) ?></span></div>
      <?php endif ?>

      <form method="post" action="<?= $isLogin ? '/login' : '/register' ?>" id="auth-form" novalidate>
        <?= csrf_field() ?>

        <?php if (! $isLogin): ?>
        <div class="field"><label for="name">Full name</label>
          <div class="control"><input id="name" name="name" type="text" value="<?= esc(old('name')) ?>" required minlength="2" maxlength="80" autocomplete="name" placeholder="Juan Dela Cruz"></div></div>
        <?php endif ?>

        <div class="field"><label for="username">Username</label>
          <div class="control"><input id="username" name="username" type="text" value="<?= esc(old('username')) ?>" required maxlength="<?= $isLogin ? 40 : 30 ?>" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="Enter your username" <?= $isLogin ? 'autofocus' : '' ?>></div></div>

        <div class="field"><label for="password">Password</label>
          <div class="control has-toggle"><input id="password" name="password" type="password" required maxlength="100" autocomplete="<?= $isLogin ? 'current-password' : 'new-password' ?>" placeholder="<?= $isLogin ? 'Enter your password' : 'At least 8 characters' ?>"><button type="button" class="toggle" data-toggle="password" aria-label="Show password">Show</button></div></div>

        <?php if (! $isLogin): ?>
        <div class="field"><label for="password_confirm">Confirm password</label>
          <div class="control has-toggle"><input id="password_confirm" name="password_confirm" type="password" required maxlength="100" autocomplete="new-password" placeholder="Repeat your password"><button type="button" class="toggle" data-toggle="password_confirm" aria-label="Show password">Show</button></div></div>
        <?php endif ?>

        <button class="submit" type="submit"><span class="spinner"></span><span class="label"><?= $isLogin ? 'Sign in' : 'Create account' ?></span></button>
      </form>

      <?php if ($isLogin): ?>
      <div class="demo">
        <h3>DEMO ACCOUNTS — CLICK TO FILL</h3>
        <button type="button" data-fill="admin|admin123"><span>Admin</span><span>admin / admin123</span></button>
        <button type="button" data-fill="staff|staff123"><span>Farmer/Staff</span><span>staff / staff123</span></button>
        <button type="button" data-fill="resident|resident123"><span>Customer</span><span>resident / resident123</span></button>
      </div>
      <p class="switch">New to FarmConnect? <a href="/register">Join the community</a></p>
      <?php else: ?>
      <p class="switch">Already have an account? <a href="/login">Sign in</a></p>
      <?php endif ?>

      <a class="back" href="/">← Back to home</a>
    </div>
  </main>
</div>

<script src="/assets/customer/auth.js" defer></script>
</body>
</html>
