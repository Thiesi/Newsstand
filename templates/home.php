<?php
use Newsstand\Groups\GroupCache as G;
use Newsstand\Web\Html;
/**
 * The front page: the status page's heading, the reader section, then the rest of the status page.
 * $statusHead and $statusRest come from status/index.html in this repository (trusted, not escaped);
 * they are null when that file is missing, and the page then shows the reader section alone.
 *
 * @var callable $h @var callable $x @var View $view @var ?string $statusHead @var ?string $statusRest
 * @var bool $built @var ?array $meta @var array $top @var int $topCount @var list<array{0: string, 1: int}> $active @var G $cache
 */
?>
<?php if ($statusHead !== null): ?>
<?= $statusHead ?>
<?php else: ?>
<section class="wrap page-head">
  <div class="eyebrow">Channel 7 · Usenet</div>
  <h1>News.<wbr>NetWorkXXIII.de</h1>
  <p class="lead">Read Usenet in your browser, no account needed.</p>
</section>
<?php endif ?>

<section class="wrap console" id="read" aria-labelledby="read-title">
  <h2 class="section-title" id="read-title">Read in the browser</h2>
  <p class="lead">All <?= $built ? $h(Html::number((int) $meta['count'])) . ' ' : '' ?>groups on this server, no account needed. Sign in with your NETWORK XXIII account to post.</p>
  <?= $view->render('partials/search-form', ['q' => '']) ?>
  <?php if (!$built): ?>
  <div class="tile"><p>The group list has not been built yet. Run <code>bin/refresh-groups.php</code>.</p></div>
  <?php else: ?>
  <div class="two-col">
    <section aria-labelledby="h-hier">
      <h3 id="h-hier" class="section-title">Largest hierarchies</h3>
      <?= $view->render('partials/node-list', ['prefix' => '', 'children' => $top, 'cache' => $cache]) ?>
      <p><a class="btn" href="/browse">All <?= $h(Html::number($topCount)) ?> hierarchies, A–Z</a></p>
    </section>
    <section aria-labelledby="h-active">
      <h3 id="h-active" class="section-title">On air</h3>
      <p class="muted small">Most new articles since <?= $h(Html::date((int) $meta['snapshot'])) ?>.</p>
      <?php if ($active === []): ?>
        <p class="muted">Quiet so far. Activity shows up after the group list has been refreshed a few times.</p>
      <?php else: ?>
      <ol class="active-list">
        <?php foreach ($active as [$name, $new]): ?>
        <li><a href="<?= $h(Html::groupUrl($name)) ?>"><?= $h($name) ?></a> <span class="num small muted"><?= $h(Html::number($new)) ?> new</span></li>
        <?php endforeach ?>
      </ol>
      <?php endif ?>
    </section>
  </div>
  <?php endif ?>
</section>

<?php if ($statusRest !== null): ?>
<?= $statusRest ?>
<?php endif ?>
