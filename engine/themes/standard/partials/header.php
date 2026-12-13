<?php
/** サイトのヘッダー(ロゴ、グローバルメニュー、言語切り替え)。メニューは _site.yml の sections から作る。 */
$current = rawurldecode($currentUrl);
?>
<header class="st-header">
  <div class="st-header-inner">
    <?= $partial('logo') ?>
    <button class="st-menu-toggle" type="button" aria-controls="st-nav" aria-expanded="false">
      <span class="st-menu-icon" aria-hidden="true"></span><span class="st-sr"><?= $e($t('menu')) ?></span>
    </button>
    <nav id="st-nav" class="st-nav" aria-label="<?= $e($t('main_menu')) ?>">
      <ul class="st-nav-list">
<?php foreach ($menu as $item): $children = $item['children'] ?? []; ?>
        <li class="st-nav-item<?= $children ? ' has-children' : '' ?><?= $isCurrent($item['url']) ? ' is-current' : '' ?>">
          <a href="<?= $url($item['url']) ?>"<?= $current === $item['url'] ? ' aria-current="page"' : '' ?>>
            <span class="st-nav-en"><?= $e($item['title']) ?></span>
<?php if (!empty($item['sub'])): ?>
            <span class="st-nav-ja"><?= $e($item['sub']) ?></span>
<?php endif ?>
          </a>
<?php if ($children): ?>
          <ul class="st-subnav">
<?php foreach ($children as $child): ?>
            <li><a href="<?= $url($child['url']) ?>"<?= $current === $child['url'] ? ' aria-current="page"' : '' ?>><?= $e($child['title']) ?></a></li>
<?php endforeach ?>
          </ul>
<?php endif ?>
        </li>
<?php endforeach ?>
      </ul>
<?php if (count($languages) > 1): ?>
      <ul class="st-langs" aria-label="<?= $e($t('language')) ?>">
<?php foreach ($languages as $l): ?>
        <li><a href="<?= $e($l['href']) ?>" hreflang="<?= $e($l['hreflang']) ?>" lang="<?= $e($l['hreflang']) ?>"<?= $l['current'] ? ' aria-current="true"' : '' ?>><?= $e($l['label']) ?></a></li>
<?php endforeach ?>
      </ul>
<?php elseif ($langSwitch): ?>
      <a class="st-lang" href="<?= $url($langSwitch['url']) ?>"><?= $e($langSwitch['title']) ?></a>
<?php endif ?>
    </nav>
  </div>
</header>
