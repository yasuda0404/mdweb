<?php
/** ページの見出し部分(パンくず、小見出し、タイトル、タグ)。$kicker・$kickerDate・$tags を渡せる。 */
?>
<div class="st-page-head">
  <div class="st-container">
    <?= $partial('breadcrumb') ?>
<?php if (!empty($kicker)): ?>
    <p class="st-kicker"><?= $e($kicker) ?><?php if (!empty($kickerDate)): ?> <time datetime="<?= $e($kickerDate) ?>"><?= $e(str_replace('-', '.', $kickerDate)) ?></time><?php endif ?></p>
<?php endif ?>
<?php if (!empty($forceTitle) || $showTitle): ?>
    <h1 class="st-page-title"><?= $e($title) ?></h1>
<?php endif ?>
<?php if (!empty($tags)): ?>
    <ul class="st-tags">
<?php foreach ($tags as $tag): ?>
      <li><a href="<?= $url('/' . ($page['collection'] ?? '') . '/?tag=' . rawurlencode($tag)) ?>"><?= $e($tagLabels[$tag] ?? $tag) ?></a></li>
<?php endforeach ?>
    </ul>
<?php endif ?>
  </div>
</div>
