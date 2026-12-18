<?php
/** @var callable $h @var callable $x @var string $title @var string $description @var string $content @var string $mainSite */
$main = rtrim($mainSite, '/');
?>
<!DOCTYPE html>
<html lang="en" data-skin="raza">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $x($title) ?> · News · NETWORK XXIII</title>
<meta name="description" content="<?= $x($description) ?>">
<meta name="theme-color" content="#cd2127">
<meta name="darkreader-lock">
<link rel="icon" href="<?= $h($main) ?>/networkxxiii-23.svg" type="image/svg+xml">
<link rel="stylesheet" href="<?= $h($main) ?>/site.css">
<?php $v = '?v=' . $h($assetVersion ?? ''); ?>
<link rel="stylesheet" href="/app.css<?= $v ?>">
<?php if ($statusAssets ?? false): ?>
<link rel="stylesheet" href="/status.css<?= $v ?>">
<script src="/status.js<?= $v ?>" defer></script>
<?php endif ?>
<?php if ($readerScript ?? false): ?>
<script src="/reader.js<?= $v ?>" defer></script>
<?php endif ?>
<link rel="stylesheet" href="/console.css<?= $v ?>">
</head>
<body<?= ($statusAssets ?? false) ? ' data-src="/status/data/"' : '' ?>>
<a class="skip-content" href="#main">Skip to content</a>
<header class="top">
  <div class="wrap">
    <a class="brand" href="<?= $h($main) ?>/" aria-label="NETWORK XXIII home">
      <img src="<?= $h($main) ?>/networkxxiii-landscape.svg" alt="NETWORK XXIII" width="150" height="48">
    </a>
    <nav class="main news-nav" aria-label="News">
      <a href="/browse">Groups</a>
      <a href="/search">Search</a>
      <a href="/#status">Status</a>
      <a href="/#peering">Peering</a>
    </nav>
    <div class="account<?= ($currentUser ?? null) !== null ? ' logged-in' : '' ?>">
      <?php if (($currentUser ?? null) !== null): ?>
        <?php $who = (string) ($userName ?? ''); $whoAttrs = 'title="Signed in as ' . $h($who) . ' · your account" aria-label="Signed in as ' . $h($who) . '. Your account"'; ?>
        <?php if (($accountUrl ?? '') !== ''): ?>
          <a class="btn who" href="<?= $h($accountUrl) ?>" <?= $whoAttrs ?>><span class="who-icon" aria-hidden="true"></span><span class="who-name"><?= $h($who) ?></span></a>
        <?php else: ?>
          <span class="btn who" title="Signed in as <?= $h($who) ?>"><span class="who-icon" aria-hidden="true"></span><span class="who-name"><?= $h($who) ?></span></span>
        <?php endif ?>
        <?php if (($accountPortal ?? '') !== ''): ?>
          <a class="portal small" href="<?= $h($accountPortal) ?>" rel="noopener">Account and password</a>
        <?php endif ?>
        <form method="post" action="/logout" class="inline-form">
          <input type="hidden" name="csrf" value="<?= $h((string) $csrf) ?>">
          <button type="submit" class="btn">Sign out</button>
        </form>
      <?php else: ?>
        <a class="btn" href="/login<?= ($loginNext ?? '/') !== '/' && ($loginNext ?? '') !== '/login' ? '?next=' . $h(rawurlencode($loginNext)) : '' ?>" rel="nofollow">Sign in</a>
      <?php endif ?>
    </div>
  </div>
</header>

<main id="main">
<?php if (isset($staleAge)): ?>
<p class="wrap stale-note" role="status">You are seeing a saved copy from <?= $h($staleAge < 120 ? $staleAge . ' seconds' : intdiv($staleAge, 60) . ' minutes') ?> ago, because the news server is busy or unavailable.</p>
<?php endif ?>
<?= $content ?>
</main>

<footer>
  <div class="wrap">
    <div class="fine">
      <span>Part of <a href="<?= $h($main) ?>/">NETWORK XXIII</a> · Channel 7 · Red sector</span>
      <span>Usenet via News.NETWORKXXIII.de · addresses are partly hidden</span>
      <span><a href="<?= $h($main) ?>/imprint/">Legal notice</a> · <a href="<?= $h($main) ?>/privacy/#dienst-usenet">Privacy</a></span>
    </div>
  </div>
</footer>
</body>
</html>
