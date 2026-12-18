<?php
use Newsstand\Web\Html;
/** @var callable $h @var string $group @var int $number @var array $thread @var string $label @var bool $head */
// $text is fixed markup from this file. The key is shown (as <kbd>) only when reader.js runs, and is
// marked as data-key on one bar only, so the script finds one link per key.
$link = function (?int $to, string $text, string $title, string $key, string $rel = '') use ($h, $group, $number, $head): string {
    $kbd = '<kbd aria-hidden="true">' . strtoupper($key) . '</kbd>';
    if ($to === null || $to === $number) {
        return '<span class="btn" aria-disabled="true" title="' . $h($title) . '">' . $text . $kbd . '</span>';
    }
    return '<a class="btn" href="' . $h(Html::articleUrl($group, $to)) . '" title="' . $h($title . ' (key ' . strtoupper($key) . ')') . '"'
        . ($rel !== '' ? ' rel="' . $rel . '"' : '') . ($head ? ' data-key="' . $key . '"' : '') . '>' . $text . $kbd . '</a>';
};
$pos = $thread['position'];
$count = $thread['count'];
?>
<nav class="thread-nav<?= $head ? ' head' : '' ?>" aria-label="<?= $h($label) ?>">
  <p class="thread-pos num small">Message <?= $h($pos) ?> of <?= $h($count) ?> <?= $thread['complete'] ? 'in this thread' : 'of this thread found here' ?></p>
  <div class="thread-btns">
    <?= $link($thread['first'], '<span class="arrow l" aria-hidden="true">«</span>First', 'First message in this thread', 'f') ?>
    <?= $link($thread['prev'], '<span class="arrow l" aria-hidden="true">‹</span>Prev<span class="rest">ious</span>', 'Previous message in this thread', 'p', 'prev') ?>
    <?= $link($thread['next'], 'Next<span class="arrow r" aria-hidden="true">›</span>', 'Next message in this thread', 'n', 'next') ?>
    <?= $link($thread['last'], 'Last<span class="arrow r" aria-hidden="true">»</span>', 'Last message in this thread', 'l') ?>
  </div>
</nav>
