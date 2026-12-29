<?php
use Newsstand\Web\Html;
/*
 * The station's 404 (NetWorkXXIII DESIGN.md, section 11): a Farscape curse, a Kosh quote, the way back.
 * Only 404 gets this; other errors use error.php. When we know what is missing, one plain line says so.
 */
/** @var callable $h @var string $curse @var string $kosh @var ?string $reason @var ?string $group @var string $mainSite */
?>
<section class="wrap page-head console notfound">
  <div class="eyebrow num">Error 404 · News</div>
  <h1 class="curse"><?= $h($curse) ?></h1>
  <p class="lead">That page starbursted without us. Nothing on News answers at this address.</p>
  <?php if (($reason ?? null) !== null): ?>
  <p class="reason"><?= $h($reason) ?>
    <?php if (($group ?? null) !== null): ?><a href="<?= $h(Html::groupUrl($group)) ?>">Back to <?= $h($group) ?></a><?php else: ?><a href="/browse">Newsgroup list</a><?php endif ?></p>
  <?php endif ?>
  <blockquote class="kosh"><p>“<?= $h($kosh) ?>”</p><cite>— Kosh</cite></blockquote>
  <p class="actions">
    <a class="btn primary" href="/">Back to News</a>
    <a class="btn" href="<?= $h(rtrim($mainSite, '/')) ?>/">The programme guide</a>
  </p>
</section>
