<?php
use Newsstand\Web\Html;
/** @var callable $h @var string $title @var string $message @var int $status @var ?string $retry @var ?string $group */
?>
<section class="wrap page-head console narrow">
  <div class="eyebrow num">Error <?= $h($status) ?></div>
  <h1><?= $h($title) ?></h1>
  <p class="lead"><?= $h($message) ?></p>
  <p class="actions">
    <?php if (($retry ?? null) !== null): ?><a class="btn primary" href="<?= $h($retry) ?>">Try again</a><?php endif ?>
    <?php if (($group ?? null) !== null): ?><a class="btn" href="<?= $h(Html::groupUrl($group)) ?>">Back to <?= $h($group) ?></a><?php endif ?>
    <a class="btn" href="/browse">Newsgroup list</a>
    <a class="btn" href="/">News front page</a>
  </p>
</section>
