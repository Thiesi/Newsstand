<?php
use Newsstand\Web\Html;
/** @var callable $h @var string $group @var int $number @var array $thread @var string $label @var bool $head */
$link = function (?int $to, string $text, string $title, string $rel = '') use ($h, $group, $number): string {
    if ($to === null || $to === $number) {
        return '<span class="btn" aria-disabled="true" title="' . $h($title) . '">' . $text . '</span>';
    }
    return '<a class="btn" href="' . $h(Html::articleUrl($group, $to)) . '" title="' . $h($title) . '"' . ($rel !== '' ? ' rel="' . $rel . '"' : '') . '>' . $text . '</a>';
};
$pos = $thread['position'];
$count = $thread['count'];
?>
<nav class="thread-nav<?= $head ? ' head' : '' ?>" aria-label="<?= $h($label) ?>">
  <p class="thread-pos num small">Message <?= $h($pos) ?> of <?= $h($count) ?> <?= $thread['complete'] ? 'in this thread' : 'of this thread found here' ?></p>
  <div class="thread-btns">
    <?= $link($thread['first'], '<span class="arrow" aria-hidden="true">«</span>First', 'First message in this thread') ?>
    <?= $link($thread['prev'], '<span class="arrow" aria-hidden="true">‹</span>Prev<span class="rest">ious</span>', 'Previous message in this thread', 'prev') ?>
    <?= $link($thread['next'], 'Next<span class="arrow" aria-hidden="true">›</span>', 'Next message in this thread', 'next') ?>
    <?= $link($thread['last'], 'Last<span class="arrow" aria-hidden="true">»</span>', 'Last message in this thread') ?>
  </div>
</nav>
