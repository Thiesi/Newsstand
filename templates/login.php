<?php /** @var callable $h @var string $next @var string $error @var string $mainSite */ ?>
<section class="wrap page-head form-page console narrow">
  <div class="eyebrow">Sign in</div>
  <h1>Sign in to post</h1>
  <p class="form-error" role="alert"><?= $h($error) ?></p>
  <p class="lead">You sign in with your NETWORK XXIII account at the station's sign-in page. Once signed in, you see full addresses and can post. Newsstand never sees your password.</p>
  <div class="actions">
    <a class="btn primary" href="/login<?= $next !== '/' ? '?next=' . $h(rawurlencode($next)) : '' ?>" rel="nofollow">Try again</a>
    <a class="btn" href="/">Back to the front page</a>
  </div>
  <p class="muted small"><a href="<?= $h(rtrim($mainSite, '/')) ?>/privacy/#dienst-usenet">Privacy</a></p>
</section>
