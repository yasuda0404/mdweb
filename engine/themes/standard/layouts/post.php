<?php
/**
 * 記事(記事型カテゴリーのページ)。日付・タグ・本文に加えて、
 *   view: tiles のカテゴリー(実績など) → 下に同じタグの記事をタイルで
 *   view: list のカテゴリー(ニュースなど) → 横に最近の記事
 */
$dir = $page['collection'];
$sec = $section ?? ['dir' => $dir, 'title' => $dir, 'view' => 'list'];
$others = array_values(array_filter($index->collection([$dir]), static fn ($p) => $p['url'] !== $page['url']));
$tags = $page['tags'] ?? [];
$tiles = $sec['view'] === 'tiles';
if ($tiles) {
    $related = array_slice(array_values(array_filter($others, static fn ($p) => (bool) array_intersect($tags, $p['tags']))), 0, 4);
} else {
    $recent = array_slice($others, 0, 5);
}
$listUrl = '/' . $sec['dir'] . '/';
?>
<?= $partial('head') ?>
<?= $partial('header') ?>
<main id="main" class="st-main">
  <?= $partial('page-head', ['kicker' => $sec['title'], 'kickerDate' => $date, 'forceTitle' => true, 'tags' => $tags]) ?>
  <div class="st-container<?= $tiles ? '' : ' st-with-side' ?>">
    <article class="markdown-body st-body">
      <?= $content ?>
    </article>
<?php if (!$tiles): ?>
    <aside class="st-side">
      <section class="st-recent" aria-labelledby="st-recent-title">
        <h2 id="st-recent-title" class="st-side-title"><?= $e($t('recent', ['section' => $sec['title']])) ?></h2>
        <ul>
<?php foreach ($recent as $p): ?>
          <li><a href="<?= $url($p['url']) ?>"><?php if ($p['date']): ?><time datetime="<?= $e($p['date']) ?>"><?= $e(str_replace('-', '.', (string) $p['date'])) ?></time><?php endif ?><?= $e($p['title']) ?></a></li>
<?php endforeach ?>
        </ul>
        <p><a class="st-more-link" href="<?= $url($listUrl) ?>"><?= $e($t('to_list', ['section' => $sec['title']])) ?></a></p>
      </section>
    </aside>
<?php endif ?>
  </div>
<?php if ($tiles && $related): ?>
  <section class="st-container st-related" aria-labelledby="st-related-title">
    <h2 id="st-related-title" class="st-section-title"><span>Related</span><?= $e($t('related', ['section' => $sec['title']])) ?></h2>
    <?= $partial('tiles', ['pages' => $related]) ?>
  </section>
<?php endif ?>
<?php if ($tiles): ?>
  <p class="st-container st-back"><a class="st-button st-button-ghost" href="<?= $url($listUrl) ?>"><?= $e($t('to_list', ['section' => $sec['title']])) ?></a></p>
<?php endif ?>
</main>
<?= $partial('footer') ?>
