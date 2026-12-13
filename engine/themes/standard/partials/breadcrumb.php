<?php
/** パンくずリスト(フォルダの階層から作る)。 */
?>
<nav class="st-breadcrumb" aria-label="<?= $e($t('breadcrumb')) ?>">
  <ol>
<?php foreach ($breadcrumbs as $i => $crumb): ?>
<?php if ($i === array_key_last($breadcrumbs)): ?>
    <li aria-current="page"><?= $e($crumb['title']) ?></li>
<?php else: ?>
    <li><a href="<?= $url($crumb['url']) ?>"><?= $e($i === 0 ? $t('home') : $crumb['title']) ?></a></li>
<?php endif ?>
<?php endforeach ?>
  </ol>
</nav>
