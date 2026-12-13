<?php
/**
 * 固定ページ。固定ページ型のカテゴリーでページが 2 つ以上あれば、横にカテゴリー内のメニューを出す。
 */
$sideItems = [];
if ($section !== null && $section['type'] === 'pages') {
    $sectionUrl = '/' . $section['dir'] . '/';
    $top = $index->findByUrl($sectionUrl);
    $sideItems = array_merge($top ? [$top] : [], $childrenOf($sectionUrl));
    if (count($sideItems) < 2) {
        $sideItems = [];
    }
}
?>
<?= $partial('head') ?>
<?= $partial('header') ?>
<main id="main" class="st-main">
  <?= $partial('page-head') ?>
  <div class="st-container<?= $sideItems ? ' st-with-side' : '' ?>">
    <article class="markdown-body st-body">
      <?= $content ?>
    </article>
<?php if ($sideItems): ?>
    <aside class="st-side">
      <nav class="st-section-nav" aria-label="<?= $e($section['title']) ?>">
        <ul>
<?php foreach ($sideItems as $p): ?>
          <li><a href="<?= $url($p['url']) ?>"<?= rawurldecode($currentUrl) === $p['url'] ? ' aria-current="page"' : '' ?>><?= $e($p['title']) ?></a></li>
<?php endforeach ?>
        </ul>
      </nav>
    </aside>
<?php endif ?>
  </div>
</main>
<?= $partial('footer') ?>
