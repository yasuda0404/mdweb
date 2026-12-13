<?php
/** ページのタイル一覧($pages)。関連する記事などに使う。 */
?>
<ul class="md-list md-list-tiles">
<?php foreach ($pages as $p): ?>
  <li><a href="<?= $url($p['url']) ?>">
    <span class="md-list-thumb<?= $p['thumbnail'] ? '' : ' md-list-thumb-empty' ?>"><?php if ($p['thumbnail']): ?><img src="<?= $url($p['thumbnail']) ?>" alt="" loading="lazy"><?php endif ?></span>
    <span class="md-list-title"><?= $e($p['title']) ?></span>
  </a></li>
<?php endforeach ?>
</ul>
